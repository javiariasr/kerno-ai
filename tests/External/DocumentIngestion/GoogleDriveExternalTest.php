<?php

declare(strict_types=1);

namespace App\Tests\External\DocumentIngestion;

use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleDriveClient;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleDriveDocumentSource;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleServiceAccountKey;
use App\DocumentIngestion\Infrastructure\GoogleDrive\ServiceAccountTokenProvider;
use App\DocumentIngestion\Infrastructure\Security\SodiumCredentialCipher;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Contra Google Drive real, con una cuenta de servicio de pruebas y una
 * carpeta compartida con ella (lectura). Excluido por defecto
 * (phpunit.dist.xml) y omitido si faltan las variables:
 *
 *     docker compose exec \
 *         -e GOOGLE_DRIVE_TEST_KEY_FILE=/ruta/en/el/contenedor/clave.json \
 *         -e GOOGLE_DRIVE_TEST_FOLDER_ID=1AbC... \
 *         app bin/phpunit --group external --filter GoogleDrive
 *
 * La clave solo se lee del archivo indicado; el test no la copia ni la
 * muestra.
 */
#[Group('external')]
final class GoogleDriveExternalTest extends TestCase
{
    public function testVerifiesListsAndDownloadsFromARealFolder(): void
    {
        $keyFile = getenv('GOOGLE_DRIVE_TEST_KEY_FILE');
        $folderId = getenv('GOOGLE_DRIVE_TEST_FOLDER_ID');
        if (!\is_string($keyFile) || '' === $keyFile || !\is_string($folderId) || '' === $folderId) {
            self::markTestSkipped('Definir GOOGLE_DRIVE_TEST_KEY_FILE y GOOGLE_DRIVE_TEST_FOLDER_ID.');
        }
        $json = file_get_contents($keyFile);
        self::assertIsString($json, 'No se puede leer GOOGLE_DRIVE_TEST_KEY_FILE.');
        $key = GoogleServiceAccountKey::fromJson($json);

        $cipher = new SodiumCredentialCipher(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $clock = new NativeClock('UTC');
        $connection = SourceConnection::register(
            new SourceConnectionId('019b3000-0000-7000-8000-0000000000c1'),
            SourceProvider::GoogleDrive,
            'Prueba externa',
            $cipher->encrypt($key->json()),
            $key->clientEmail(),
            new SourceUserId('019b3000-0000-7000-8000-0000000000b1'),
            $clock->now(),
        );
        $key->wipe();

        $http = HttpClient::create();
        $tokens = new ServiceAccountTokenProvider($http, $cipher, $clock);
        $source = new GoogleDriveDocumentSource(new GoogleDriveClient($http, $tokens), $tokens);

        $source->verifyConnection($connection);

        $folder = $source->describeFolder($connection, new RemoteId($folderId));
        self::assertSame($folderId, $folder->id->value);

        $downloadable = null;
        $count = 0;
        foreach ($source->listFilesRecursively($connection, $folder->id) as $file) {
            ++$count;
            if (null === $downloadable && !$file->isShortcut && null !== $file->expectedFormat()) {
                $downloadable = $file;
            }
        }
        self::assertGreaterThan(0, $count, 'La carpeta de prueba debe contener al menos un archivo.');

        if (null === $downloadable) {
            self::markTestIncomplete('La carpeta no contiene ningún archivo en un formato admitido para probar la descarga.');
        }

        $target = tempnam(sys_get_temp_dir(), 'kerno-drive-');
        self::assertIsString($target);
        try {
            $source->download($connection, $downloadable, $target, Document::MAX_SIZE_BYTES);
            self::assertGreaterThan(0, filesize($target));
        } finally {
            @unlink($target);
        }
    }
}
