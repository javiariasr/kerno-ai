<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Department;

use App\IdentityAccess\Domain\Department\Exception\InvalidDepartmentName;

final class Department
{
    private const int NAME_MAX_LENGTH = 120;

    private string $name;
    private bool $active;
    private \DateTimeImmutable $updatedAt;

    private function __construct(
        private readonly DepartmentId $id,
        private readonly DepartmentCode $code,
        string $name,
        private readonly \DateTimeImmutable $createdAt,
    ) {
        $this->name = self::validName($name);
        $this->active = true;
        $this->updatedAt = $createdAt;
    }

    public static function create(DepartmentId $id, DepartmentCode $code, string $name, \DateTimeImmutable $now): self
    {
        return new self($id, $code, $name, $now);
    }

    public function rename(string $name, \DateTimeImmutable $now): void
    {
        $name = self::validName($name);
        if ($name === $this->name) {
            return;
        }

        $this->name = $name;
        $this->updatedAt = $now;
    }

    /**
     * Un departamento inactivo deja de conceder acceso a sus miembros, pero se
     * conserva para no perder la trazabilidad de documentos y auditoría.
     */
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

    public function id(): DepartmentId
    {
        return $this->id;
    }

    public function code(): DepartmentCode
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private static function validName(string $name): string
    {
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw InvalidDepartmentName::fromValue($name, self::NAME_MAX_LENGTH);
        }

        return $name;
    }
}
