<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query\Source;

use App\DocumentIngestion\Domain\Source\SyncCounters;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\SyncTrigger;

final readonly class SyncRunView
{
    public function __construct(
        public string $id,
        public string $mappingId,
        public SyncTrigger $trigger,
        public ?string $requestedBy,
        public ?string $requesterName,
        public SyncRunStatus $status,
        public SyncCounters $counters,
        public ?string $error,
        public \DateTimeImmutable $queuedAt,
        public ?\DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $finishedAt,
    ) {
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }
}
