<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Escaneo fallido: no se borró nada (D19). actor es null si el propietario
 * ya no está autorizado o si la ejecución se dio por colgada.
 */
final readonly class SourceSyncFailed implements Event
{
    public function __construct(
        public ?SecurityContext $actor,
        public string $syncRunId,
        public string $mappingId,
        public string $departmentId,
        public string $trigger,
        public ?string $requestedBy,
        public string $error,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
