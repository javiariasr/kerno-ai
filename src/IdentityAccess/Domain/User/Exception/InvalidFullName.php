<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User\Exception;

final class InvalidFullName extends \InvalidArgumentException
{
    public static function fromValue(string $value, int $maxLength): self
    {
        return new self(\sprintf('El nombre "%s" debe tener entre 1 y %d caracteres.', $value, $maxLength));
    }
}
