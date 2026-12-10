<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Query;

use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\User\UserReadModel;
use App\IdentityAccess\Application\User\UserSearchCriteria;
use App\IdentityAccess\Application\User\View\UserPage;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\User\Role;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListUsersHandler
{
    public function __construct(
        private UserReadModel $users,
    ) {
    }

    public function __invoke(ListUsers $query): UserPage
    {
        $query->actor->isAdmin() || throw AccessDenied::adminRequired($query->actor);

        return $this->users->search(new UserSearchCriteria(
            $query->search,
            null === $query->departmentId ? null : (new DepartmentId($query->departmentId))->value,
            null === $query->role ? null : Role::fromString($query->role)->value,
            $query->active,
            $query->page,
            $query->perPage,
        ));
    }
}
