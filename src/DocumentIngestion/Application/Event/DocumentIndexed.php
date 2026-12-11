<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Lo publica el worker: actor es quien pidió el procesamiento, con sus
 * departamentos en ese momento.
 */
final readonly class DocumentIndexed implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $documentId,
        public string $departmentId,
        public string $fileName,
        public int $generation,
        public int $chunkCount,
        public ?int $pageCount,
        public string $embeddingModel,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
