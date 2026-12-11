<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Security;

use App\DocumentIngestion\Infrastructure\Security\SodiumCredentialCipher;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La clave de .env.test es válida para SodiumCredentialCipher, que la recibe
 * con %env(base64:INTEGRATION_ENCRYPTION_KEY)%. Hasta que un adaptador
 * inyecte el puerto CredentialCipher (paso 4), el contenedor de test lo
 * elimina por no usado; la inyección la comprueba lint:container.
 */
final class CredentialCipherWiringTest extends KernelTestCase
{
    public function testTestEnvironmentKeyIsAValidSodiumKey(): void
    {
        self::bootKernel();
        $encoded = $_SERVER['INTEGRATION_ENCRYPTION_KEY'] ?? $_ENV['INTEGRATION_ENCRYPTION_KEY'] ?? null;
        self::assertIsString($encoded, 'INTEGRATION_ENCRYPTION_KEY debe estar en .env.test');

        $key = base64_decode($encoded, true);
        self::assertIsString($key);
        self::assertSame(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES, \strlen($key));

        $cipher = new SodiumCredentialCipher($key);
        self::assertSame('{"secreto":true}', $cipher->decrypt($cipher->encrypt('{"secreto":true}')));
    }
}
