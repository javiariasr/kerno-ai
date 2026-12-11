<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * actor es null cuando no se pudo reconstruir el contexto de quien pidió el
 * procesamiento (usuario desactivado o borrado); requestedBy lo identifica
 * siempre.
 */
final readonly class DocumentIngestionFailed implements Event
{
    public function __construct(
        public ?SecurityContext $actor,
        public string $requestedBy,
        public string $documentId,
        public string $departmentId,
        public string $fileName,
        public int $generation,
        public int $attempts,
        public string $reason,
        public ?string $detail,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
