<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

final readonly class ReactivateDepartment implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $departmentId,
    ) {
    }
}
