<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion\Source;

use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\Tests\Support\DocumentIngestion\ServiceAccountKeyFixture;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Alta y prueba de la conexión con una cuenta de servicio (D14). El JSON de
 * la clave no debe llegar a la base de datos, al profiler ni a los logs.
 */
final class GoogleDriveConnectionAdminTest extends SourceWebTestCase
{
    private const array MULTIPART = ['CONTENT_TYPE' => 'multipart/form-data; boundary=kerno'];

    public function testTheAdminUploadsTheKeyAndSeesTheEmailToShareFoldersWith(): void
    {
        $this->logInAsAdmin();
        $crawler = $this->client->request('GET', '/admin/integrations/google-drive');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-test=no-connection]'));
        clearstatcache();
        $logOffset = is_file(self::logFile()) ? (int) filesize(self::logFile()) : 0;
        self::assertSame('/admin/integrations/google-drive', $crawler->filter('[data-test=nav-google-drive]')->attr('href'));

        $this->client->enableProfiler();
        $this->client->request('POST', '/admin/integrations/google-drive', [
            '_token' => $this->registerToken($crawler),
            'name' => 'Drive corporativo',
        ], ['credentials_file' => $this->keyFile()], self::MULTIPART);

        self::assertResponseRedirects('/admin/integrations/google-drive', 303);
        $this->assertNothingSensitiveIn($this->profileDump(), 'el profiler');

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert.is-success', 'Comparte las carpetas de Drive con '.self::PRINCIPAL);
        $panel = $crawler->filter('[data-test=connection]');
        self::assertCount(1, $panel);
        self::assertSame('active', $panel->attr('data-status'));
        self::assertSame(self::PRINCIPAL, $panel->filter('[data-test=principal-email]')->text());
        self::assertSame(self::PRINCIPAL, $panel->filter('[data-controller=clipboard]')->attr('data-clipboard-text-value'));
        self::assertCount(1, $panel->filter('[data-test=copy-email][data-action="clipboard#copy"]'));
        self::assertStringContainsString('Activa', $panel->filter('[data-test=connection-status]')->text());
        self::assertCount(1, $panel->filter('[data-test=verify]'));

        $row = $this->connection()->fetchAssociative('SELECT * FROM source_connections');
        self::assertIsArray($row);
        self::assertSame('Drive corporativo', $row['name']);
        self::assertSame(self::PRINCIPAL, $row['principal_email']);
        self::assertStringStartsWith('v1:', (string) $row['encrypted_credentials']);
        $this->assertNothingSensitiveIn(json_encode($this->connection()->fetchAllAssociative('SELECT * FROM source_connections'), \JSON_THROW_ON_ERROR), 'source_connections');
        $this->assertNothingSensitiveIn(json_encode($this->connection()->fetchAllAssociative('SELECT * FROM audit_logs'), \JSON_THROW_ON_ERROR), 'audit_logs');
        $this->assertNothingSensitiveIn((string) @file_get_contents(self::logFile(), offset: $logOffset), 'el log');
    }

    public function testThePastedKeyNeverReachesTheProfiler(): void
    {
        $this->logInAsAdmin();
        $crawler = $this->client->request('GET', '/admin/integrations/google-drive');

        $this->client->enableProfiler();
        $this->client->request('POST', '/admin/integrations/google-drive', [
            '_token' => $this->registerToken($crawler),
            'credentials_json' => ServiceAccountKeyFixture::json(),
        ], [], self::MULTIPART);

        self::assertResponseRedirects('/admin/integrations/google-drive', 303);
        $profile = $this->profileDump();
        $this->assertNothingSensitiveIn($profile, 'el profiler');
        self::assertStringNotContainsString('credentials_json', $profile);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT count(*) FROM source_connections'));
    }

    public function testAnInvalidKeyIsRejectedWithoutEchoingIt(): void
    {
        $this->logInAsAdmin();
        $crawler = $this->client->request('GET', '/admin/integrations/google-drive');
        $json = str_replace('service_account', 'authorized_user', ServiceAccountKeyFixture::json());

        $this->client->enableProfiler();
        $crawler = $this->client->request('POST', '/admin/integrations/google-drive', [
            '_token' => $this->registerToken($crawler),
            'credentials_json' => $json,
        ], [], self::MULTIPART);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('La clave no es válida', $crawler->filter('[data-test=error]')->text());
        self::assertSame('', $crawler->filter('textarea[name=credentials_json]')->text());
        $this->assertNothingSensitiveIn((string) $this->client->getResponse()->getContent(), 'la respuesta');
        $this->assertNothingSensitiveIn($this->profileDump(), 'el profiler');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT count(*) FROM source_connections'));
    }

    public function testAnEmptyFormAsksForTheKey(): void
    {
        $this->logInAsAdmin();
        $crawler = $this->client->request('GET', '/admin/integrations/google-drive');

        $crawler = $this->client->request('POST', '/admin/integrations/google-drive', ['_token' => $this->registerToken($crawler)], [], self::MULTIPART);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Sube el archivo JSON', $crawler->filter('[data-test=error]')->text());
    }

    /**
     * Un envío urlencoded dejaría el cuerpo entero en Request::getContent(),
     * que el profiler guarda.
     */
    public function testTheKeyIsOnlyAcceptedAsMultipart(): void
    {
        $this->logInAsAdmin();
        $crawler = $this->client->request('GET', '/admin/integrations/google-drive');

        $this->client->request('POST', '/admin/integrations/google-drive', [
            '_token' => $this->registerToken($crawler),
            'credentials_json' => ServiceAccountKeyFixture::json(),
        ]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT count(*) FROM source_connections'));
    }

    public function testGoogleRejectingTheKeyIsReported(): void
    {
        $this->remote->rejectCredentials(RemoteAccessDenied::because('invalid_grant: Bearer ya29.token-filtrado'));
        $this->logInAsAdmin();
        $crawler = $this->client->request('GET', '/admin/integrations/google-drive');

        $crawler = $this->client->request('POST', '/admin/integrations/google-drive', ['_token' => $this->registerToken($crawler)], ['credentials_file' => $this->keyFile()], self::MULTIPART);

        self::assertResponseStatusCodeSame(422);
        $error = $crawler->filter('[data-test=error]')->text();
        self::assertStringContainsString('invalid_grant', $error);
        self::assertStringNotContainsString('ya29.token-filtrado', $error);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT count(*) FROM source_connections'));
    }

    public function testTheSameServiceAccountCannotBeAddedTwice(): void
    {
        $this->registerConnection();
        $this->logInAsAdmin();
        $crawler = $this->client->request('GET', '/admin/integrations/google-drive');

        $crawler = $this->client->request('POST', '/admin/integrations/google-drive', ['_token' => $this->registerToken($crawler)], ['credentials_file' => $this->keyFile()], self::MULTIPART);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Ya existe una conexión', $crawler->filter('[data-test=error]')->text());
    }

    public function testTheRegisterFormRequiresAValidCsrfToken(): void
    {
        $this->logInAsAdmin();

        $this->client->request('POST', '/admin/integrations/google-drive', ['_token' => 'falso'], ['credentials_file' => $this->keyFile()], self::MULTIPART);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTestingTheConnectionShowsItsStatusAndError(): void
    {
        $this->registerConnection();
        $this->logInAsAdmin();

        $this->remote->rejectCredentials(RemoteAccessDenied::because('Google rechazó las credenciales: invalid_grant'));
        $crawler = $this->verify();
        self::assertSelectorTextContains('.alert.is-error', 'no supera la prueba');
        self::assertSame('invalid', $crawler->filter('[data-test=connection]')->attr('data-status'));
        self::assertStringContainsString('invalid_grant', $crawler->filter('[data-test=connection-error]')->text());

        $this->remote->rejectCredentials(null);
        $crawler = $this->verify();
        self::assertSelectorTextContains('.alert.is-success', 'responde correctamente');
        self::assertSame('active', $crawler->filter('[data-test=connection]')->attr('data-status'));
        self::assertCount(0, $crawler->filter('[data-test=connection-error]'));
    }

    /**
     * Todos los collectores del perfil (request, logger, messenger, db…)
     * menos form: en Symfony 8.2.1 FormDataCollector::__serialize() falla
     * si el perfil ya se guardó una vez (recorre por referencia un Data ya
     * clonado). Esta página no usa el componente Form a propósito.
     */
    private function profileDump(): string
    {
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $dump = '';
        foreach ($profile->getCollectors() as $name => $collector) {
            if ('form' !== $name) {
                $dump .= serialize($collector);
            }
        }
        self::assertStringContainsString('admin/integrations/google-drive', $dump);

        return $dump;
    }

    private function verify(): Crawler
    {
        $crawler = $this->client->request('GET', '/admin/integrations/google-drive');
        $token = (string) $crawler->filter('form[action$="/verify"] input[name=_token]')->attr('value');
        $this->client->request('POST', '/admin/integrations/google-drive/'.self::CONNECTION.'/verify', ['_token' => $token]);
        self::assertResponseRedirects('/admin/integrations/google-drive', 303);

        return $this->client->followRedirect();
    }

    private function registerToken(Crawler $crawler): string
    {
        return (string) $crawler->filter('[data-test=register-form] input[name=_token]')->attr('value');
    }

    private function keyFile(): UploadedFile
    {
        return new UploadedFile($this->tempFile(ServiceAccountKeyFixture::json()), 'kerno-test-a1b2c3.json', 'application/json', null, true);
    }

    private static function logFile(): string
    {
        $kernel = self::$kernel ?? throw new \LogicException('Kernel no arrancado.');

        return $kernel->getLogDir().'/'.$kernel->getEnvironment().'.log';
    }

    private function assertNothingSensitiveIn(string $haystack, string $where): void
    {
        foreach (['BEGIN PRIVATE KEY', 'private_key', ServiceAccountKeyFixture::privateKeyFragment(), 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0'] as $secret) {
            self::assertStringNotContainsString($secret, $haystack, \sprintf('%s contiene "%s"', $where, $secret));
        }
    }
}
