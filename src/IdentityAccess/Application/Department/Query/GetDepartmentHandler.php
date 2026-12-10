<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\Query;

use App\IdentityAccess\Application\Department\DepartmentReadModel;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\Department\Exception\DepartmentNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetDepartmentHandler
{
    public function __construct(
        private DepartmentReadModel $departments,
    ) {
    }

    public function __invoke(GetDepartment $query): DepartmentView
    {
        $query->actor->isAdmin() || throw AccessDenied::adminRequired($query->actor);

        $id = new DepartmentId($query->departmentId);

        return $this->departments->byId($id->value) ?? throw DepartmentNotFound::withId($id);
    }
}
