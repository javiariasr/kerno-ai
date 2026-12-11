<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Domain\Source\Exception\FolderMappingNotFound;
use App\DocumentIngestion\Domain\Source\Exception\InactiveSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionNotFound;
use App\DocumentIngestion\Domain\Source\Exception\SyncAlreadyInProgress;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMappingRepository;
use App\DocumentIngestion\Domain\Source\SourceSyncRunRepository;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Id\IdGenerator;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Cada vinculación se pide con su propio RequestSourceSync (y su
 * transacción): una que no se puede sincronizar no impide las demás.
 */
#[AsMessageHandler(bus: 'ingestion.bus')]
final readonly class SyncDueMappingsHandler
{
    public function __construct(
        private FolderDepartmentMappingRepository $mappings,
        private SourceSyncRunRepository $runs,
        private CommandBus $commands,
        private IdGenerator $ids,
        private Clock $clock,
    ) {
    }

    /**
     * @return list<string> ids de las vinculaciones puestas en cola
     */
    public function __invoke(SyncDueMappings $message): array
    {
        $trigger = SyncTrigger::from($message->trigger);
        if ($trigger->requiresRequester()) {
            throw new \InvalidArgumentException(\sprintf('SyncDueMappings no admite el disparador %s.', $trigger->value));
        }

        $queued = [];
        foreach ($this->mappings->activeIds() as $id) {
            $mapping = $this->mappings->ofId($id);
            if (null === $mapping || !$this->isDue($mapping, $message->minIntervalSeconds)) {
                continue;
            }

            try {
                $this->commands->dispatch(new RequestSourceSync($id->value, $this->ids->next(), $trigger->value));
                $queued[] = $id->value;
            } catch (SyncAlreadyInProgress|InactiveSourceConnection|SourceConnectionNotFound|InvalidSourceTransition|FolderMappingNotFound) {
                // Se reintenta en la siguiente pasada.
            }
        }

        return $queued;
    }

    private function isDue(FolderDepartmentMapping $mapping, int $minIntervalSeconds): bool
    {
        $now = $this->clock->now();
        $active = $this->runs->activeOf($mapping->id());
        if (null !== $active && !$active->isStale($now, RequestSourceSyncHandler::STALE_RUN_SECONDS)) {
            return false;
        }
        $last = $mapping->lastSyncedAt();

        return null === $last || $now->getTimestamp() - $last->getTimestamp() >= $minIntervalSeconds;
    }
}
