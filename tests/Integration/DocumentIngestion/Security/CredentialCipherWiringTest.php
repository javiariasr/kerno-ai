<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Security;

use App\DocumentIngestion\Domain\Source\CredentialCipher;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleDriveDocumentSource;
use App\DocumentIngestion\Infrastructure\Security\SodiumCredentialCipher;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * El contenedor real construye el cifrado con la clave de .env.test
 * (%env(base64:INTEGRATION_ENCRYPTION_KEY)%) y el adaptador de Drive que lo
 * usa. Los alias test.* de services.yaml evitan que el contenedor de test los
 * elimine por no usados.
 */
final class CredentialCipherWiringTest extends KernelTestCase
{
    public function testTheContainerBuildsTheSodiumCipherWithTheEnvironmentKey(): void
    {
        $cipher = self::getContainer()->get('test.credential_cipher');

        self::assertInstanceOf(CredentialCipher::class, $cipher);
        self::assertInstanceOf(SodiumCredentialCipher::class, $cipher);
        self::assertSame('{"secreto":true}', $cipher->decrypt($cipher->encrypt('{"secreto":true}')));
    }

    public function testTheContainerBuildsTheGoogleDriveAdapter(): void
    {
        self::assertInstanceOf(GoogleDriveDocumentSource::class, self::getContainer()->get('test.google_drive.document_source'));
    }
}
