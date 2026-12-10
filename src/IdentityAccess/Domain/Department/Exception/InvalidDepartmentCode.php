<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Department\Exception;

final class InvalidDepartmentCode extends \InvalidArgumentException
{
    public static function fromValue(string $value): self
    {
        return new self(\sprintf('"%s" no es un código de departamento válido: se admiten de 2 a 32 caracteres A-Z, 0-9 y "_".', $value));
    }
}
