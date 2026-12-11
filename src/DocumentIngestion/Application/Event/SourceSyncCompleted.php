<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Escaneo terminado con un listado completo. actor es el propietario en cuyo
 * nombre se sincronizó; requestedBy, quien la pidió si fue manual.
 */
final readonly class SourceSyncCompleted implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $syncRunId,
        public string $mappingId,
        public string $departmentId,
        public string $trigger,
        public ?string $requestedBy,
        public int $filesSeen,
        public int $filesNew,
        public int $filesChanged,
        public int $filesUnchanged,
        public int $filesRemoved,
        public int $filesSkipped,
        public int $filesDuplicate,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
