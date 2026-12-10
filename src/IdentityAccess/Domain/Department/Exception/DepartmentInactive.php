<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Department\Exception;

use App\IdentityAccess\Domain\Department\DepartmentCode;

final class DepartmentInactive extends \DomainException
{
    public static function cannotAssign(DepartmentCode $code): self
    {
        return new self(\sprintf('El departamento %s está inactivo y no se puede asignar a usuarios.', $code));
    }
}
