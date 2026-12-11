<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

final class InvalidSourceConnection extends \InvalidArgumentException
{
    public static function invalidName(string $name): self
    {
        return new self(\sprintf('"%s" no es un nombre de conexión válido (1 a 100 caracteres).', $name));
    }

    public static function invalidPrincipalEmail(string $email): self
    {
        return new self(\sprintf('"%s" no es un email de cuenta de servicio válido.', $email));
    }

    public static function emptyError(): self
    {
        return new self('Una conexión no válida necesita el error de la comprobación.');
    }
}
