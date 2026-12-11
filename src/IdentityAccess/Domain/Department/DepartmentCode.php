<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Department;

use App\IdentityAccess\Domain\Department\Exception\InvalidDepartmentCode;

/**
 * Identificador legible y estable del departamento. No cambia una vez creado
 * porque el mapeo de grupos LDAP/AD del Hito 5 se apoyará en él.
 */
final readonly class DepartmentCode implements \Stringable
{
    private const string PATTERN = '/^[A-Z0-9_]{2,32}$/D';

    public function __construct(
        public string $value,
    ) {
        if (1 !== preg_match(self::PATTERN, $value)) {
            throw InvalidDepartmentCode::fromValue($value);
        }
    }

    public function equals(self $other): bool
    {
        return $other->value === $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
