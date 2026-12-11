<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * El archivo cambió en el origen (D17) o de nombre (D18): mismo documento,
 * nueva generación en cola. previousContentHash es igual a contentHash si
 * solo cambió el nombre.
 */
final readonly class RemoteDocumentContentReplaced implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $documentId,
        public string $departmentId,
        public string $mappingId,
        public string $externalId,
        public string $fileName,
        public ?string $previousFileName,
        public string $previousContentHash,
        public string $contentHash,
        public int $sizeBytes,
        public int $generation,
        public string $trigger,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
