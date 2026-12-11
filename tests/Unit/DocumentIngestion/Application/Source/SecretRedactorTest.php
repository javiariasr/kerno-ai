<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Source\SecretRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecretRedactorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function secrets(): iterable
    {
        yield 'cabecera Authorization' => ['Petición fallida con Authorization: Bearer ya29.a0AfB_secreto-123', 'ya29.a0AfB_secreto-123'];
        yield 'token Bearer suelto' => ['token Bearer abc.def-ghi rechazado', 'abc.def-ghi'];
        yield 'token de Google' => ['token ya29.c.c0ASRK0Gb-largo caducado', 'ya29.c.c0ASRK0Gb-largo'];
        yield 'aserción JWT' => ['aserción eyJhbGciOiJSUzI1NiJ9.eyJpc3MiOiJ4In0.c2lnbmF0dXJh inválida', 'eyJhbGciOiJSUzI1NiJ9'];
        yield 'clave PEM' => ["clave -----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBg\n-----END PRIVATE KEY----- rota", 'MIIEvQIBADANBg'];
        yield 'clave PEM truncada' => ["clave -----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBg", 'MIIEvQIBADANBg'];
        yield 'JSON de credenciales' => ['{"type":"service_account","private_key":"-----BEGIN...\\nabc","client_email":"x@y.z"}', 'BEGIN'];
        yield 'access_token en JSON' => ['{"access_token":"tok-123","expires_in":3599}', 'tok-123'];
        yield 'parámetro de URL' => ['GET https://x.test/files?access_token=tok-456&alt=media', 'tok-456'];
        yield 'formulario OAuth' => ['grant_type=jwt&assertion=abc.def.ghi', 'abc.def.ghi'];
        yield 'credenciales cifradas' => ['valor v1:QUJDREVGR0hJSktMTU5PUFFSU1RVVg== inválido', 'QUJDREVGR0hJSktMTU5PUFFSU1RVVg=='];
    }

    #[DataProvider('secrets')]
    public function testRemovesSecrets(string $text, string $secret): void
    {
        $redacted = SecretRedactor::redact($text);

        self::assertStringNotContainsString($secret, $redacted);
        self::assertStringContainsString(SecretRedactor::REDACTED, $redacted);
    }

    public function testKeepsAnOrdinaryErrorReadable(): void
    {
        $message = 'La API de Drive no está disponible tras varios intentos: HTTP 503 backendError: Backend Error';

        self::assertSame($message, SecretRedactor::redact($message));
    }

    public function testKeepsTheFieldNames(): void
    {
        self::assertSame('{"access_token": "[oculto]","expires_in":3599}', SecretRedactor::redact('{"access_token":"tok","expires_in":3599}'));
        self::assertSame('Authorization: [oculto]', SecretRedactor::redact('Authorization: Bearer xyz'));
    }

    public function testShortensLongMessagesToOneLine(): void
    {
        $redacted = SecretRedactor::redact("línea uno\nlínea dos ".str_repeat('x', 1000));

        self::assertStringStartsWith('línea uno línea dos', $redacted);
        self::assertSame(SecretRedactor::MAX_LENGTH, mb_strlen($redacted));
    }
}
