<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Department\Exception;

use App\IdentityAccess\Domain\Department\DepartmentId;

final class DepartmentNotFound extends \DomainException
{
    public static function withId(DepartmentId $id): self
    {
        return new self(\sprintf('No existe el departamento %s.', $id));
    }
}
