<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

/**
 * Quita de un texto de error lo que pueda ser un secreto antes de guardarlo
 * o auditarlo: tokens Bearer y de Google (ya29.*), aserciones JWT, claves
 * PEM, campos JSON de credenciales y parámetros de URL sensibles. Los
 * adaptadores ya no incluyen secretos en sus mensajes; esto cubre los
 * errores de terceros (cliente HTTP, base de datos) que llegan sin filtrar.
 */
final class SecretRedactor
{
    public const string REDACTED = '[oculto]';
    public const int MAX_LENGTH = 500;

    /** @var array<string, string> patrón => sustitución */
    private const array PATTERNS = [
        // Bloques PEM completos o truncados.
        '/-----BEGIN [A-Z ]+-----.*?(?:-----END [A-Z ]+-----|$)/s' => self::REDACTED,
        // Campos JSON con credenciales, con su valor entrecomillado.
        '/"(private_key|private_key_id|client_secret|access_token|refresh_token|id_token|assertion|password)"\s*:\s*"(?:[^"\\\\]|\\\\.)*"/i' => '"$1": "'.self::REDACTED.'"',
        // Esquemas de autorización y la cabecera completa.
        '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i' => '$1 '.self::REDACTED,
        '/\bAuthorization\s*:\s*[^,;\n]+/i' => 'Authorization: '.self::REDACTED,
        // Tokens de acceso de Google y JWT (tres segmentos base64url).
        '/\bya29\.[A-Za-z0-9._-]+/' => self::REDACTED,
        '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/' => self::REDACTED,
        // Parámetros de consulta o de formulario sensibles.
        '/\b(access_token|refresh_token|assertion|key|token|client_secret|password)=[^&\s"\']+/i' => '$1='.self::REDACTED,
        // Credenciales cifradas de una conexión ("v1:base64").
        '/\bv[1-9][0-9]{0,2}:[A-Za-z0-9+\/]{16,}={0,2}/' => self::REDACTED,
    ];

    public static function redact(string $text): string
    {
        $redacted = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text) ?? self::REDACTED;
        $redacted = trim(preg_replace('/\s+/u', ' ', $redacted) ?? '');

        return mb_substr($redacted, 0, self::MAX_LENGTH);
    }
}
