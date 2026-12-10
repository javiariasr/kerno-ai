<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\Query;

use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Query;

/**
 * @implements Query<DepartmentView>
 */
final readonly class GetDepartment implements Query
{
    public function __construct(
        public SecurityContext $actor,
        public string $departmentId,
    ) {
    }
}
