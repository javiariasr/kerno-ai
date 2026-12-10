<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Solo el nombre es editable: el código no cambia tras la creación.
 */
final readonly class UpdateDepartment implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $departmentId,
        public string $name,
    ) {
    }
}
