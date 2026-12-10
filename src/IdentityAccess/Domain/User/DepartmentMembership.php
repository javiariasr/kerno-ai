<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentId;

/**
 * Pertenencia de un usuario a un departamento. Solo la crea y la elimina el
 * agregado User.
 */
final class DepartmentMembership
{
    public function __construct(
        private readonly User $user,
        private readonly Department $department,
        private readonly \DateTimeImmutable $assignedAt,
    ) {
    }

    public function user(): User
    {
        return $this->user;
    }

    public function department(): Department
    {
        return $this->department;
    }

    public function departmentId(): DepartmentId
    {
        return $this->department->id();
    }

    public function assignedAt(): \DateTimeImmutable
    {
        return $this->assignedAt;
    }
}
