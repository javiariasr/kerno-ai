<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Security;

/**
 * Error de configuración de INTEGRATION_ENCRYPTION_KEY. El mensaje dice qué
 * falta, nunca el valor recibido.
 */
final class InvalidEncryptionKey extends \LogicException
{
    public static function missing(): self
    {
        return new self('Falta INTEGRATION_ENCRYPTION_KEY: genera una clave de 32 bytes en base64 y guárdala en .env.local o en el vault (ver .env).');
    }

    public static function wrongLength(int $bytes): self
    {
        return new self(\sprintf('INTEGRATION_ENCRYPTION_KEY debe medir %d bytes una vez decodificada de base64; mide %d.', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $bytes));
    }
}
