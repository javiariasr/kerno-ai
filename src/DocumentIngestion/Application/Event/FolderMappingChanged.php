<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Cambio de estado o de propietario hecho por un responsable: change es
 * paused, resumed o adopted. status y ownerId son los valores resultantes.
 */
final readonly class FolderMappingChanged implements Event
{
    public const string PAUSED = 'paused';
    public const string RESUMED = 'resumed';
    public const string ADOPTED = 'adopted';

    public function __construct(
        public SecurityContext $actor,
        public string $mappingId,
        public string $departmentId,
        public string $change,
        public string $status,
        public string $ownerId,
        public ?string $previousOwnerId,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
