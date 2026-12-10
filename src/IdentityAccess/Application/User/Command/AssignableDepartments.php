<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\Department\DepartmentRepository;
use App\IdentityAccess\Domain\Department\Exception\DepartmentNotFound;

/**
 * Carga los departamentos que se van a asignar a un usuario y falla si alguno
 * no existe. Que estén activos lo comprueba el agregado User.
 */
final readonly class AssignableDepartments
{
    public function __construct(
        private DepartmentRepository $departments,
    ) {
    }

    /**
     * @param list<string> $departmentIds
     *
     * @return list<Department>
     */
    public function load(array $departmentIds): array
    {
        $ids = [];
        foreach ($departmentIds as $departmentId) {
            $id = new DepartmentId($departmentId);
            $ids[$id->value] = $id;
        }

        $found = [];
        foreach ($this->departments->ofIds(array_values($ids)) as $department) {
            $found[$department->id()->value] = $department;
        }

        foreach ($ids as $value => $id) {
            if (!isset($found[$value])) {
                throw DepartmentNotFound::withId($id);
            }
        }

        return array_values($found);
    }
}
