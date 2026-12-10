<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User\Exception;

final class PasswordTooWeak extends \InvalidArgumentException
{
    public static function create(int $minLength, int $maxLength): self
    {
        return new self(\sprintf('La contraseña debe tener al menos %d caracteres y no superar %d bytes.', $minLength, $maxLength));
    }
}
