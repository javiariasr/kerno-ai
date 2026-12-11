<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

/**
 * El mensaje nunca incluye el valor recibido: podría ser una credencial en
 * claro pasada por error.
 */
final class InvalidEncryptedCredentials extends \InvalidArgumentException
{
    public static function malformed(): self
    {
        return new self('Las credenciales cifradas no tienen el formato "v{versión}:{base64}".');
    }
}
