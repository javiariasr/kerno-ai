<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Console;

use App\DocumentIngestion\Application\Command\MarkDocumentFailed;
use App\DocumentIngestion\Application\Command\ReprocessDocument;
use App\DocumentIngestion\Application\Query\DocumentListCriteria;
use App\DocumentIngestion\Application\Query\DocumentView;
use App\DocumentIngestion\Application\Query\ListDocuments;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\Exception\DocumentNotFound;
use App\DocumentIngestion\Domain\Document\Exception\InvalidStatusTransition;
use App\DocumentIngestion\Domain\Document\FailureReason;
use App\IdentityAccess\Application\Department\DepartmentReadModel;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Application\User\UserReadModel;
use App\IdentityAccess\Application\User\UserSearchCriteria;
use App\IdentityAccess\Application\User\View\UserView;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Vuelve a poner en cola documentos fallidos o atascados. Actúa en nombre
 * de un usuario (--as) con ROLE_MANAGER y solo sobre los departamentos de
 * ese usuario: el reprocesado queda auditado con su identidad, como si lo
 * hubiera pedido desde la web. No hay un actor de sistema que se salte el
 * aislamiento por departamento.
 *
 * Un documento atascado (extracting o embedding sin cambios desde hace
 * --stuck-minutes) se cierra primero como failed por timeout y después se
 * reprocesa: su worker murió sin que Messenger llegara a reintentarlo.
 */
#[AsCommand(
    name: 'kerno:documents:reprocess',
    description: 'Vuelve a procesar documentos fallidos o atascados de los departamentos de un usuario.',
)]
final readonly class ReprocessDocumentsCommand
{
    private const int PAGE_SIZE = DocumentListCriteria::MAX_PER_PAGE;
    // Se comprueba antes de consultar: PostgreSQL rechaza un uuid mal formado
    // con un error de SQL en lugar de no encontrar nada.
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(
        private CommandBus $commands,
        private QueryBus $queries,
        #[Autowire(service: 'ingestion.bus')]
        private MessageBusInterface $ingestionBus,
        private SecurityContextProvider $security,
        private UserReadModel $users,
        private DepartmentReadModel $departments,
        private Clock $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Email o id del usuario (ROLE_MANAGER o ROLE_ADMIN) en cuyo nombre se reprocesa')]
        ?string $as = null,
        #[Option('Estado de los documentos a reprocesar (solo "failed")')]
        ?string $status = null,
        #[Option('Documentos en extracting o embedding sin cambios desde hace más de --stuck-minutes')]
        bool $stuck = false,
        #[Option('Minutos sin cambios para considerar atascado un documento')]
        int $stuckMinutes = 15,
        #[Option('Código o id de un departamento del usuario')]
        ?string $department = null,
        #[Option('Muestra los documentos sin reprocesarlos')]
        bool $dryRun = false,
    ): int {
        if (null === $as || '' === trim($as)) {
            throw new InvalidArgumentException('Indica con --as el usuario en cuyo nombre se reprocesa.');
        }
        if ($stuck === (null !== $status)) {
            throw new InvalidArgumentException('Indica --status=failed o --stuck (uno de los dos).');
        }
        if (null !== $status && DocumentStatus::Failed->value !== $status) {
            throw new InvalidArgumentException('--status solo admite "failed".');
        }
        if ($stuckMinutes < 1) {
            throw new InvalidArgumentException('--stuck-minutes debe ser al menos 1.');
        }

        $actor = $this->actor(trim($as));
        if (!$actor->hasRole('ROLE_MANAGER')) {
            throw new InvalidArgumentException(\sprintf('%s no tiene ROLE_MANAGER.', $actor->email));
        }
        $departmentId = null === $department ? null : $this->departmentId($actor, trim($department));

        $documents = $stuck
            ? [
                ...$this->find($actor, DocumentStatus::Extracting, $departmentId, $stuckMinutes),
                ...$this->find($actor, DocumentStatus::Embedding, $departmentId, $stuckMinutes),
            ]
            : $this->find($actor, DocumentStatus::Failed, $departmentId, null);

        if ([] === $documents) {
            $io->success('No hay documentos que reprocesar.');

            return Command::SUCCESS;
        }

        $io->table(
            ['Id', 'Archivo', 'Departamento', 'Estado', 'Actualizado'],
            array_map(static fn (DocumentView $d): array => [
                $d->id, $d->fileName, $d->departmentCode, $d->status->value, $d->updatedAt->format('Y-m-d H:i'),
            ], $documents),
        );
        if ($dryRun) {
            $io->note(\sprintf('--dry-run: %d documentos se reprocesarían.', \count($documents)));

            return Command::SUCCESS;
        }

        $done = 0;
        foreach ($documents as $document) {
            try {
                if ($stuck) {
                    $this->ingestionBus->dispatch(new MarkDocumentFailed(
                        $document->id,
                        $actor->userId,
                        $document->generation,
                        FailureReason::Timeout->value,
                        \sprintf('Sin cambios desde %s: cerrado por kerno:documents:reprocess.', $document->updatedAt->format('Y-m-d H:i')),
                    ));
                }
                $this->commands->dispatch(new ReprocessDocument($actor, $document->id));
                ++$done;
            } catch (InvalidStatusTransition|DocumentNotFound|AccessDenied $e) {
                // Cambió de estado entre el listado y ahora (lo retomó el worker o se borró).
                $io->warning(\sprintf('%s: %s', $document->fileName, $e->getMessage()));
            }
        }

        $io->success(\sprintf('%d de %d documentos en cola para reprocesar.', $done, \count($documents)));

        return $done === \count($documents) ? Command::SUCCESS : Command::FAILURE;
    }

    private function actor(string $emailOrId): SecurityContext
    {
        $userId = $emailOrId;
        if (str_contains($emailOrId, '@')) {
            $matches = array_values(array_filter(
                $this->users->search(new UserSearchCriteria($emailOrId))->items,
                static fn (UserView $user): bool => 0 === strcasecmp($user->email, $emailOrId),
            ));
            $userId = $matches[0]->id ?? throw new InvalidArgumentException(\sprintf('No existe el usuario %s.', $emailOrId));
        }

        if (1 !== preg_match(self::UUID, $userId)) {
            throw new InvalidArgumentException(\sprintf('"%s" no es un email ni un id de usuario.', $emailOrId));
        }

        try {
            return $this->security->forUser($userId);
        } catch (NotAuthenticated $e) {
            throw new InvalidArgumentException(\sprintf('Usuario no válido: %s', $e->getMessage()), 0, $e);
        }
    }

    private function departmentId(SecurityContext $actor, string $codeOrId): string
    {
        $view = 1 === preg_match(self::UUID, $codeOrId) ? $this->departments->byId(strtolower($codeOrId)) : null;
        if (null === $view) {
            foreach ($this->departments->search($codeOrId, false) as $candidate) {
                if (0 === strcasecmp($candidate->code, $codeOrId)) {
                    $view = $candidate;
                    break;
                }
            }
        }
        if (null === $view || !$actor->hasDepartment($view->id)) {
            throw new InvalidArgumentException(\sprintf('%s no pertenece al departamento %s.', $actor->email, $codeOrId));
        }

        return $view->id;
    }

    /**
     * @return list<DocumentView>
     */
    private function find(SecurityContext $actor, DocumentStatus $status, ?string $departmentId, ?int $stuckMinutes): array
    {
        $updatedBefore = null === $stuckMinutes ? null : $this->clock->now()->modify(\sprintf('-%d minutes', $stuckMinutes));
        $documents = [];
        $page = 1;
        do {
            $result = $this->queries->ask(new ListDocuments($actor, new DocumentListCriteria(
                departmentId: $departmentId,
                status: $status->value,
                page: $page,
                perPage: self::PAGE_SIZE,
                updatedBefore: $updatedBefore,
            )));
            array_push($documents, ...$result->items);
            ++$page;
        } while ($page <= $result->pageCount());

        return $documents;
    }
}
