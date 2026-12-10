<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Department\Exception;

final class InvalidDepartmentName extends \InvalidArgumentException
{
    public static function fromValue(string $value, int $maxLength): self
    {
        return new self(\sprintf('El nombre de departamento "%s" debe tener entre 1 y %d caracteres.', $value, $maxLength));
    }
}
