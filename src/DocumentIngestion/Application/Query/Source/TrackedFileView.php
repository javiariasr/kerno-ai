<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query\Source;

use App\DocumentIngestion\Domain\Source\TrackedFileStatus;

final readonly class TrackedFileView
{
    public function __construct(
        public string $id,
        public string $externalId,
        public string $remoteName,
        public string $remoteMimeType,
        public ?int $remoteSizeBytes,
        public \DateTimeImmutable $remoteModifiedAt,
        public TrackedFileStatus $status,
        public ?string $documentId,
        public ?string $duplicateOf,
        public ?string $detail,
        public \DateTimeImmutable $lastSeenAt,
    ) {
    }
}
