<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query;

use App\DocumentIngestion\Domain\Document\DocumentStatus;

final readonly class DocumentView
{
    public function __construct(
        public string $id,
        public string $departmentId,
        public string $departmentCode,
        public string $departmentName,
        public string $fileName,
        public string $format,
        public int $sizeBytes,
        public string $contentHash,
        public DocumentStatus $status,
        public ?string $failureReason,
        public ?string $failureDetail,
        public int $attempts,
        public int $generation,
        public ?int $pageCount,
        public int $chunkCount,
        public ?string $embeddingModel,
        public string $uploadedBy,
        public string $uploaderName,
        public \DateTimeImmutable $uploadedAt,
        public ?\DateTimeImmutable $lastIndexedAt,
        public \DateTimeImmutable $updatedAt,
        public string $source = 'upload',
        public ?string $externalId = null,
    ) {
    }

    /**
     * Importado de una carpeta vinculada: se gestiona desde allí (D25).
     */
    public function isRemote(): bool
    {
        return 'upload' !== $this->source;
    }

    public function isInProgress(): bool
    {
        return $this->status->isInProgress();
    }
}
