<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Cambio de nombre: es el único dato editable de un departamento.
 */
final readonly class DepartmentUpdated implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $departmentId,
        public string $code,
        public string $previousName,
        public string $newName,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
