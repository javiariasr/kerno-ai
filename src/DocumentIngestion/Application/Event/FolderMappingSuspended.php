<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\Shared\Application\Bus\Event;

/**
 * Suspensión automática: el propietario ya no puede gestionar el
 * departamento (D13). No hay actor: la detecta la sincronización.
 */
final readonly class FolderMappingSuspended implements Event
{
    public function __construct(
        public string $mappingId,
        public string $departmentId,
        public string $ownerId,
        public string $reason,
        public ?string $syncRunId,
        public ?string $trigger,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
