<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\GoogleDrive;

/**
 * El JSON subido no es una clave de cuenta de servicio utilizable. Los
 * mensajes nombran el campo que falla, nunca su valor: el JSON contiene la
 * clave privada.
 */
final class InvalidServiceAccountKey extends \InvalidArgumentException
{
    public static function notJson(): self
    {
        return new self('El archivo no es un JSON válido.');
    }

    public static function notAServiceAccount(string $type): self
    {
        // type no es secreto, pero se acota por si el archivo es otra cosa.
        return new self(\sprintf('Se esperaba una clave de cuenta de servicio ("type": "service_account") y el archivo es de tipo "%s".', mb_substr($type, 0, 40)));
    }

    public static function missingField(string $field): self
    {
        return new self(\sprintf('Falta el campo "%s" o está vacío.', $field));
    }

    public static function invalidClientEmail(): self
    {
        return new self('El campo "client_email" no es un email válido.');
    }

    public static function untrustedTokenUri(): self
    {
        return new self('El campo "token_uri" no apunta al servicio de tokens de Google por HTTPS.');
    }

    public static function invalidPrivateKey(): self
    {
        return new self('El campo "private_key" no contiene una clave privada RSA PEM válida.');
    }

    public static function weakPrivateKey(int $bits): self
    {
        return new self(\sprintf('La clave privada RSA mide %d bits; el mínimo es 2048.', $bits));
    }
}
