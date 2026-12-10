<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User\Exception;

final class InvalidHashedPassword extends \InvalidArgumentException
{
    public static function create(int $maxLength): self
    {
        return new self(\sprintf('El hash de contraseña no puede estar vacío ni superar %d caracteres.', $maxLength));
    }
}
