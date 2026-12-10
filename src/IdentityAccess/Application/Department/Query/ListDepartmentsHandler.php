<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\Query;

use App\IdentityAccess\Application\Department\DepartmentReadModel;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListDepartmentsHandler
{
    public function __construct(
        private DepartmentReadModel $departments,
    ) {
    }

    /**
     * @return list<DepartmentView>
     */
    public function __invoke(ListDepartments $query): array
    {
        $query->actor->isAdmin() || throw AccessDenied::adminRequired($query->actor);

        return $this->departments->search(trim($query->search), $query->includeInactive);
    }
}
