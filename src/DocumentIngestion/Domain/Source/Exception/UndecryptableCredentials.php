<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

/**
 * El mensaje nunca incluye el texto cifrado ni la clave.
 */
final class UndecryptableCredentials extends \RuntimeException
{
    public static function unknownKeyVersion(int $version): self
    {
        return new self(\sprintf('Las credenciales se cifraron con la versión de clave %d, que no está configurada.', $version));
    }

    public static function malformed(): self
    {
        return new self('Las credenciales cifradas están incompletas o dañadas.');
    }

    public static function authenticationFailed(): self
    {
        return new self('No se pueden descifrar las credenciales: se cifraron con otra clave o se han modificado.');
    }
}
