<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Sus miembros pierden el acceso a ese departamento en su siguiente petición:
 * SecurityContext solo incluye departamentos activos.
 */
final readonly class DeactivateDepartment implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $departmentId,
    ) {
    }
}
