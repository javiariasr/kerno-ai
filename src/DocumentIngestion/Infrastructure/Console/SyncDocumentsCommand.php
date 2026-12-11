<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Console;

use App\DocumentIngestion\Application\Query\Source\FolderMappingView;
use App\DocumentIngestion\Application\Query\Source\SourceConnectionReadModel;
use App\DocumentIngestion\Application\Query\Source\SourceConnectionView;
use App\DocumentIngestion\Application\Source\ImportRemoteFile;
use App\DocumentIngestion\Application\Source\RequestSourceSync;
use App\DocumentIngestion\Application\Source\SecretRedactor;
use App\DocumentIngestion\Application\Source\SyncFolderBinding;
use App\DocumentIngestion\Domain\Source\Exception\FolderMappingNotFound;
use App\DocumentIngestion\Domain\Source\Exception\InactiveSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionNotFound;
use App\DocumentIngestion\Domain\Source\Exception\SyncAlreadyInProgress;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Infrastructure\Health\SchedulerHealthCheck;
use App\DocumentIngestion\Infrastructure\Messenger\CapturingSourceSyncQueue;
use App\DocumentIngestion\Infrastructure\Persistence\Dbal\DbalFolderMappingReadModel;
use App\DocumentIngestion\Infrastructure\Scheduler\DocumentSyncSchedule;
use App\DocumentIngestion\Infrastructure\Scheduler\SchedulerHeartbeat;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Sincronización de las carpetas vinculadas desde la consola (D28), con
 * trigger=cli: cada escaneo actúa en nombre del propietario de su
 * vinculación (D13), no del usuario de la consola.
 *
 * - Sin opciones o con --all: las vinculaciones activas vencidas, con el
 *   mismo criterio que el schedule.
 * - --binding=ID: esa vinculación, aunque no esté vencida.
 * - --now: escaneo e importación en este proceso (para depurar); el
 *   procesamiento con Docling y Ollama sigue en el worker.
 * - --status: latido del scheduler, conexiones y última ejecución de cada
 *   vinculación.
 */
#[AsCommand(
    name: 'kerno:documents:sync',
    description: 'Sincroniza las carpetas vinculadas de Google Drive o muestra su estado.',
)]
final readonly class SyncDocumentsCommand
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(
        private CommandBus $commands,
        #[Autowire(service: 'ingestion.bus')]
        private MessageBusInterface $ingestionBus,
        private CapturingSourceSyncQueue $queue,
        private IdGenerator $ids,
        private DbalFolderMappingReadModel $mappings,
        private SourceConnectionReadModel $connections,
        private SchedulerHeartbeat $heartbeat,
        private ClockInterface $clock,
        #[Autowire(env: 'int:DRIVE_SYNC_INTERVAL')]
        private int $intervalSeconds,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Id de la vinculación que se sincroniza, aunque no esté vencida')]
        ?string $binding = null,
        #[Option('Todas las vinculaciones activas vencidas (lo que se hace sin opciones)')]
        bool $all = false,
        #[Option('Escanea e importa en este proceso en lugar de dejarlo en cola')]
        bool $now = false,
        #[Option('Muestra el estado del scheduler, las conexiones y las vinculaciones')]
        bool $status = false,
    ): int {
        if ($status) {
            if (null !== $binding || $all || $now) {
                throw new InvalidArgumentException('--status no se combina con otras opciones.');
            }
            $this->renderStatus($io);

            return Command::SUCCESS;
        }
        if (null !== $binding && $all) {
            throw new InvalidArgumentException('Indica --binding o --all, no los dos.');
        }
        if (null !== $binding && 1 !== preg_match(self::UUID, $binding)) {
            throw new InvalidArgumentException(\sprintf('"%s" no es un id de vinculación.', $binding));
        }

        if ($now) {
            $this->queue->startCapturing();
        }
        try {
            $mappingIds = null === $binding ? $this->queueDue($io) : $this->queueOne($io, strtolower($binding));
            if (null === $mappingIds) {
                return Command::FAILURE;
            }
            if ([] === $mappingIds) {
                $io->success('No hay vinculaciones vencidas.');

                return Command::SUCCESS;
            }

            if (!$now) {
                $io->success(\sprintf('%d sincronización(es) en cola; las procesa el servicio scheduler.', \count($mappingIds)));

                return Command::SUCCESS;
            }

            $failures = $this->runCaptured($io);
            $this->renderMappings($io, array_values(array_filter(
                $this->mappings->listAllForOperators(),
                static fn (FolderMappingView $mapping): bool => \in_array($mapping->id, $mappingIds, true),
            )));

            return 0 === $failures ? Command::SUCCESS : Command::FAILURE;
        } finally {
            if ($now) {
                // Lo que no se llegó a manejar (por un error) va a la cola real.
                $this->queue->stopCapturing();
            }
        }
    }

    /**
     * @return list<string>
     */
    private function queueDue(SymfonyStyle $io): array
    {
        $envelope = $this->ingestionBus->dispatch(
            DocumentSyncSchedule::tick($this->intervalSeconds, SyncTrigger::Cli->value),
            [new ReceivedStamp('cli')],
        );
        $result = $envelope->last(HandledStamp::class)?->getResult();
        $mappingIds = \is_array($result) ? array_values(array_filter($result, 'is_string')) : [];
        foreach ($mappingIds as $mappingId) {
            $io->writeln(\sprintf('En cola: %s', $mappingId));
        }

        return $mappingIds;
    }

    /**
     * @return list<string>|null null si no se pudo poner en cola
     */
    private function queueOne(SymfonyStyle $io, string $mappingId): ?array
    {
        try {
            $this->commands->dispatch(new RequestSourceSync($mappingId, $this->ids->next(), SyncTrigger::Cli->value));
        } catch (FolderMappingNotFound|InvalidSourceTransition|InactiveSourceConnection|SourceConnectionNotFound|SyncAlreadyInProgress $e) {
            $io->error($e->getMessage());

            return null;
        }
        $io->writeln(\sprintf('En cola: %s', $mappingId));

        return [$mappingId];
    }

    /**
     * Maneja los escaneos y las importaciones que generan, en orden. Una
     * importación que falla por un error transitorio se deja pendiente.
     */
    private function runCaptured(SymfonyStyle $io): int
    {
        $scans = $imports = $failures = 0;
        while (null !== ($message = $this->queue->next())) {
            $isScan = $message instanceof SyncFolderBinding;
            try {
                $this->ingestionBus->dispatch($message, [new ReceivedStamp($isScan ? 'async_source_sync' : 'async_source_import')]);
                $isScan ? ++$scans : ++$imports;
            } catch (\Throwable $e) {
                ++$failures;
                $cause = $e instanceof HandlerFailedException ? ($e->getWrappedExceptions()[array_key_first($e->getWrappedExceptions())] ?? $e) : $e;
                $io->warning(\sprintf(
                    '%s %s: %s',
                    $isScan ? 'Escaneo' : 'Importación',
                    $message instanceof ImportRemoteFile ? $message->trackedFileId : $message->syncRunId,
                    SecretRedactor::redact($cause->getMessage()),
                ));
            }
        }
        $io->writeln(\sprintf('Escaneos: %d. Importaciones: %d. Con error: %d.', $scans, $imports, $failures));

        return $failures;
    }

    private function renderStatus(SymfonyStyle $io): void
    {
        $io->section('Scheduler');
        $lastBeat = $this->heartbeat->lastBeat(DocumentSyncSchedule::NAME);
        $interval = $this->intervalSeconds;
        $age = null === $lastBeat ? null : $this->clock->now()->getTimestamp() - $lastBeat->getTimestamp();
        $alive = null !== $age && $age <= SchedulerHealthCheck::MISSED_INTERVALS * $interval;
        $io->table(['Schedule', 'Intervalo', 'Último latido', 'Hace', 'Estado'], [[
            DocumentSyncSchedule::NAME,
            $interval.' s',
            $lastBeat?->format('Y-m-d H:i:s') ?? '-',
            null === $age ? '-' : $age.' s',
            $alive ? 'activo' : 'sin latido',
        ]]);

        $io->section('Conexiones');
        $connections = $this->connections->list();
        [] === $connections
            ? $io->writeln('No hay conexiones.')
            : $io->table(['Nombre', 'Cuenta', 'Estado', 'Comprobada', 'Vinculaciones', 'Error'], array_map(
                static fn (SourceConnectionView $c): array => [
                    $c->name, $c->principalEmail, $c->status->value, $c->lastCheckedAt->format('Y-m-d H:i'), $c->mappingCount, SecretRedactor::redact($c->lastError ?? ''),
                ],
                $connections,
            ));

        $io->section('Vinculaciones');
        $this->renderMappings($io, $this->mappings->listAllForOperators());
    }

    /**
     * @param list<FolderMappingView> $mappings
     */
    private function renderMappings(SymfonyStyle $io, array $mappings): void
    {
        if ([] === $mappings) {
            $io->writeln('No hay vinculaciones.');

            return;
        }

        $io->table(
            ['Id', 'Departamento', 'Carpeta', 'Estado', 'Propietario', 'Última ejecución', 'Vistos/nuevos/cambiados/borrados', 'Error'],
            array_map(static function (FolderMappingView $m): array {
                $run = $m->latestRun;

                return [
                    $m->id,
                    $m->departmentCode,
                    $m->remoteFolderName,
                    $m->status->value.(null === $m->suspensionReason ? '' : ' ('.$m->suspensionReason->value.')'),
                    $m->ownerName,
                    null === $run ? '-' : \sprintf('%s %s (%s)', $run->status->value, ($run->finishedAt ?? $run->queuedAt)->format('Y-m-d H:i'), $run->trigger->value),
                    null === $run ? '-' : \sprintf('%d/%d/%d/%d', $run->counters->seen, $run->counters->new, $run->counters->changed, $run->counters->removed),
                    null === $run || null === $run->error ? '' : SecretRedactor::redact($run->error),
                ];
            }, $mappings),
        );
    }
}
