<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Department\Exception;

use App\IdentityAccess\Domain\Department\DepartmentCode;

final class DepartmentCodeAlreadyInUse extends \DomainException
{
    public static function withCode(DepartmentCode $code): self
    {
        return new self(\sprintf('Ya existe un departamento con el código %s.', $code));
    }
}
