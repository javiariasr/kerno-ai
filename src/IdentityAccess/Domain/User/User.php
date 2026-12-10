<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\Department\Exception\DepartmentInactive;
use App\IdentityAccess\Domain\User\Exception\InvalidFullName;

final class User
{
    private const int FULL_NAME_MAX_LENGTH = 150;

    private string $fullName;
    private bool $active;
    private \DateTimeImmutable $updatedAt;

    /**
     * Empieza como array y Doctrine la sustituye por su PersistentCollection al
     * persistir o cargar. El tipo admite ambas para que Domain no dependa de
     * doctrine/collections: por eso solo se usan foreach, [] = y unset().
     *
     * @var array<int, DepartmentMembership>|(\ArrayAccess<int|null, DepartmentMembership>&\Traversable<int, DepartmentMembership>)
     */
    private array|(\ArrayAccess&\Traversable) $memberships = [];

    private function __construct(
        private readonly UserId $id,
        private Email $email,
        string $fullName,
        private Role $role,
        private HashedPassword $passwordHash,
        private readonly \DateTimeImmutable $createdAt,
    ) {
        $this->fullName = self::validFullName($fullName);
        $this->active = true;
        $this->updatedAt = $createdAt;
    }

    /**
     * @param list<Department> $departments
     */
    public static function register(
        UserId $id,
        Email $email,
        string $fullName,
        Role $role,
        HashedPassword $passwordHash,
        array $departments,
        \DateTimeImmutable $now,
    ): self {
        $user = new self($id, $email, $fullName, $role, $passwordHash, $now);
        $user->reassignDepartments($departments, $now);

        return $user;
    }

    /**
     * Sustituye el conjunto de departamentos del usuario. Ignora duplicados,
     * conserva la fecha de alta de las pertenencias que se mantienen y, si
     * algún departamento está inactivo, no cambia nada.
     *
     * @param list<Department> $departments
     */
    public function reassignDepartments(array $departments, \DateTimeImmutable $now): void
    {
        $target = [];
        foreach ($departments as $department) {
            if (!$department->isActive()) {
                throw DepartmentInactive::cannotAssign($department->code());
            }
            $target[$department->id()->value] = $department;
        }

        $changed = false;
        $toRemove = [];
        foreach ($this->memberships as $key => $membership) {
            $departmentId = $membership->departmentId()->value;
            if (isset($target[$departmentId])) {
                unset($target[$departmentId]);
            } else {
                $toRemove[] = $key;
            }
        }

        foreach ($toRemove as $key) {
            unset($this->memberships[$key]);
            $changed = true;
        }

        foreach ($target as $department) {
            $this->memberships[] = new DepartmentMembership($this, $department, $now);
            $changed = true;
        }

        if ($changed) {
            $this->updatedAt = $now;
        }
    }

    public function rename(string $fullName, \DateTimeImmutable $now): void
    {
        $fullName = self::validFullName($fullName);
        if ($fullName === $this->fullName) {
            return;
        }

        $this->fullName = $fullName;
        $this->updatedAt = $now;
    }

    public function changeRole(Role $role, \DateTimeImmutable $now): void
    {
        if ($role === $this->role) {
            return;
        }

        $this->role = $role;
        $this->updatedAt = $now;
    }

    public function changePassword(HashedPassword $passwordHash, \DateTimeImmutable $now): void
    {
        $this->passwordHash = $passwordHash;
        $this->updatedAt = $now;
    }

    public function deactivate(\DateTimeImmutable $now): void
    {
        if (!$this->active) {
            return;
        }

        $this->active = false;
        $this->updatedAt = $now;
    }

    public function reactivate(\DateTimeImmutable $now): void
    {
        if ($this->active) {
            return;
        }

        $this->active = true;
        $this->updatedAt = $now;
    }

    public function id(): UserId
    {
        return $this->id;
    }

    public function email(): Email
    {
        return $this->email;
    }

    public function fullName(): string
    {
        return $this->fullName;
    }

    public function role(): Role
    {
        return $this->role;
    }

    public function passwordHash(): HashedPassword
    {
        return $this->passwordHash;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Todos los departamentos asignados, activos o no. Qué departamentos dan
     * acceso efectivo lo decide quien construye el SecurityContext.
     *
     * @return list<DepartmentId>
     */
    public function departmentIds(): array
    {
        $ids = [];
        foreach ($this->memberships as $membership) {
            $ids[] = $membership->departmentId();
        }

        return $ids;
    }

    /**
     * @return list<DepartmentMembership>
     */
    public function memberships(): array
    {
        $memberships = [];
        foreach ($this->memberships as $membership) {
            $memberships[] = $membership;
        }

        return $memberships;
    }

    public function belongsTo(DepartmentId $departmentId): bool
    {
        foreach ($this->memberships as $membership) {
            if ($membership->departmentId()->equals($departmentId)) {
                return true;
            }
        }

        return false;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private static function validFullName(string $fullName): string
    {
        $fullName = trim($fullName);
        if ('' === $fullName || mb_strlen($fullName) > self::FULL_NAME_MAX_LENGTH) {
            throw InvalidFullName::fromValue($fullName, self::FULL_NAME_MAX_LENGTH);
        }

        return $fullName;
    }
}
