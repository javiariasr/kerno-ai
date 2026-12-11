<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Event\SourceSyncFailed;
use App\DocumentIngestion\Domain\Source\Exception\FolderMappingNotFound;
use App\DocumentIngestion\Domain\Source\Exception\InactiveSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSyncRun;
use App\DocumentIngestion\Domain\Source\Exception\SyncAlreadyInProgress;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMappingRepository;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\SourceSyncRun;
use App\DocumentIngestion\Domain\Source\SourceSyncRunRepository;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Crea la ejecución en cola y envía SyncFolderBinding en la misma
 * transacción (command.bus).
 *
 * Solo puede haber una ejecución activa por vinculación (D24). Se consulta
 * antes de guardar: la violación del índice único cerraría el
 * EntityManager. Una ejecución activa desde hace más de STALE_RUN_SECONDS
 * se da por abandonada (el worker murió) y se marca como fallida.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RequestSourceSyncHandler
{
    public const int STALE_RUN_SECONDS = 3600;

    public function __construct(
        private SourceAccess $access,
        private FolderDepartmentMappingRepository $mappings,
        private SourceSyncRunRepository $runs,
        private SourceSyncQueue $queue,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws AccessDenied             sync manual sin ser responsable del departamento
     * @throws FolderMappingNotFound
     * @throws InvalidSourceTransition  la vinculación está pausada o suspendida
     * @throws InactiveSourceConnection
     * @throws SyncAlreadyInProgress
     * @throws InvalidSyncRun           actor ausente en una sync manual o presente en una automática
     */
    public function __invoke(RequestSourceSync $command): void
    {
        $trigger = SyncTrigger::from($command->trigger);
        $mapping = $this->mapping($command, $trigger);
        if (!$mapping->isSyncable()) {
            throw InvalidSourceTransition::ofMapping($mapping->id(), $mapping->status(), 'sync');
        }
        $this->access->connection($mapping->connectionId());

        $now = $this->clock->now();
        $active = $this->runs->activeOf($mapping->id());
        if (null !== $active) {
            if (!$active->isStale($now, self::STALE_RUN_SECONDS)) {
                throw SyncAlreadyInProgress::forMapping($mapping->id());
            }
            $this->abandon($active, $mapping, $now);
        }

        $run = SourceSyncRun::queue(
            new SyncRunId($command->syncRunId),
            $mapping->id(),
            $trigger,
            $trigger->requiresRequester() && null !== $command->actor ? new SourceUserId($command->actor->userId) : null,
            $now,
        );
        $this->runs->save($run);
        $this->queue->enqueueSync(new SyncFolderBinding($run->id()->value));
    }

    private function mapping(RequestSourceSync $command, SyncTrigger $trigger): FolderDepartmentMapping
    {
        if ($trigger->requiresRequester()) {
            $actor = $command->actor ?? throw InvalidSyncRun::requesterRequired($trigger);

            return $this->access->manageableMapping($actor, $command->mappingId);
        }
        if ($command->actor instanceof SecurityContext) {
            throw InvalidSyncRun::requesterNotAllowed($trigger);
        }

        $id = new FolderMappingId($command->mappingId);

        return $this->mappings->ofId($id) ?? throw FolderMappingNotFound::withId($id);
    }

    private function abandon(SourceSyncRun $run, FolderDepartmentMapping $mapping, \DateTimeImmutable $now): void
    {
        $error = \sprintf('La sincronización no terminó en %d segundos; se da por abandonada.', self::STALE_RUN_SECONDS);
        $run->fail($error, null, $now);
        $this->runs->save($run);
        $mapping->recordSyncResult($run);
        $this->mappings->save($mapping);

        $this->events->publish(new SourceSyncFailed(
            null,
            $run->id()->value,
            $mapping->id()->value,
            $mapping->departmentId()->value,
            $run->trigger()->value,
            $run->requestedBy()?->value,
            $error,
            $now,
        ));
    }
}
