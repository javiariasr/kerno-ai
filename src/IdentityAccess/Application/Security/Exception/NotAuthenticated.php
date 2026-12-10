<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Security\Exception;

final class NotAuthenticated extends \RuntimeException
{
    public static function noSession(): self
    {
        return new self('No hay ningún usuario autenticado.');
    }

    public static function unknownUser(string $userId): self
    {
        return new self(\sprintf('El usuario %s no existe.', $userId));
    }

    public static function inactiveUser(string $userId): self
    {
        return new self(\sprintf('El usuario %s está desactivado.', $userId));
    }
}
