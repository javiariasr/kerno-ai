<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Query;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\User\View\UserPage;
use App\Shared\Application\Bus\Query;

/**
 * @implements Query<UserPage>
 */
final readonly class ListUsers implements Query
{
    public function __construct(
        public SecurityContext $actor,
        public string $search = '',
        public ?string $departmentId = null,
        public ?string $role = null,
        public ?bool $active = null,
        public int $page = 1,
        public int $perPage = 25,
    ) {
    }
}
