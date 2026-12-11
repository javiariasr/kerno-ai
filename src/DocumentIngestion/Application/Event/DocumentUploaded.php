<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Los eventos de DocumentIngestion solo llevan valores primitivos y el
 * SecurityContext del actor: otros módulos (AuditCompliance) no pueden
 * depender del Domain de este.
 */
final readonly class DocumentUploaded implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $documentId,
        public string $departmentId,
        public string $fileName,
        public string $format,
        public string $source,
        public int $sizeBytes,
        public string $contentHash,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
