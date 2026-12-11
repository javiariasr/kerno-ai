<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query\Source;

use App\DocumentIngestion\Domain\Source\MappingStatus;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Domain\Source\SuspensionReason;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;

final readonly class FolderMappingView
{
    public function __construct(
        public string $id,
        public string $connectionId,
        public string $connectionName,
        public SourceProvider $provider,
        public string $principalEmail,
        public string $remoteFolderId,
        public string $remoteFolderName,
        public ?string $remoteDriveId,
        public string $departmentId,
        public string $departmentCode,
        public string $departmentName,
        public string $linkedBy,
        public string $linkedByName,
        public string $ownerId,
        public string $ownerName,
        public MappingStatus $status,
        public ?SuspensionReason $suspensionReason,
        public ?\DateTimeImmutable $lastSyncedAt,
        public ?SyncRunStatus $lastSyncStatus,
        public \DateTimeImmutable $createdAt,
        public ?SyncRunView $latestRun,
        public TrackedFileCounts $files,
    ) {
    }

    public function isSyncing(): bool
    {
        return null !== $this->latestRun && $this->latestRun->isActive();
    }
}
