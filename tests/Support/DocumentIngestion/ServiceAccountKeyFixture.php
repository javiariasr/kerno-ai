<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

/**
 * Clave JSON de cuenta de servicio con una clave RSA generada en el
 * momento (una por proceso): pasa la validación de GoogleServiceAccountKey.
 */
final class ServiceAccountKeyFixture
{
    private static ?string $privateKey = null;

    public static function json(string $clientEmail = 'kerno-sync@kerno-test.iam.gserviceaccount.com'): string
    {
        return json_encode([
            'type' => 'service_account',
            'project_id' => 'kerno-test',
            'private_key_id' => 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0',
            'private_key' => self::privateKey(),
            'client_email' => $clientEmail,
            'client_id' => '100000000000000000001',
            'auth_uri' => 'https://accounts.google.com/o/oauth2/auth',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    public static function privateKey(): string
    {
        if (null === self::$privateKey) {
            $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            $pem = '';
            if (false === $key || !openssl_pkey_export($key, $pem) || !\is_string($pem)) {
                throw new \RuntimeException('No se pudo generar la clave RSA de prueba.');
            }
            self::$privateKey = $pem;
        }

        return self::$privateKey;
    }

    /**
     * Un fragmento del cuerpo de la clave, para buscarlo en lo que no debe
     * contenerla.
     */
    public static function privateKeyFragment(): string
    {
        $lines = explode("\n", trim(self::privateKey()));

        return $lines[5];
    }
}
