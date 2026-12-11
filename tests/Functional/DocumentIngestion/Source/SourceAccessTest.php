<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion\Source;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Quién llega a cada página de las fuentes remotas (D10, D25).
 */
final class SourceAccessTest extends SourceWebTestCase
{
    public function testAnonymousUsersAreSentToLogin(): void
    {
        $this->client->request('GET', '/documents/sources');
        self::assertRedirectsToLogin($this->client);

        $this->client->request('GET', '/admin/integrations/google-drive');
        self::assertRedirectsToLogin($this->client);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forbiddenToEmployees(): iterable
    {
        yield 'carpetas' => ['GET', '/documents/sources'];
        yield 'vincular' => ['POST', '/documents/sources/link'];
        yield 'acción' => ['POST', '/documents/sources/'.self::MAPPING.'/sync'];
        yield 'conexión' => ['GET', '/admin/integrations/google-drive'];
        yield 'alta de conexión' => ['POST', '/admin/integrations/google-drive'];
        yield 'prueba de conexión' => ['POST', '/admin/integrations/google-drive/'.self::CONNECTION.'/verify'];
    }

    #[DataProvider('forbiddenToEmployees')]
    public function testEmployeesGet403(string $method, string $uri): void
    {
        $this->linkFolder();
        $this->logInAs('ana@empresa.es');

        $this->client->request($method, $uri);

        self::assertResponseStatusCodeSame(403);
    }

    public function testEmployeesDoNotSeeTheSourcesLink(): void
    {
        $this->logInAs('ana@empresa.es');

        $crawler = $this->client->request('GET', '/documents');

        self::assertCount(0, $crawler->filter('[data-test=nav-sources]'));
    }

    public function testManagersCannotOpenTheConnectionPanel(): void
    {
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->client->request('GET', '/documents');
        self::assertSame('/documents/sources', $crawler->filter('[data-test=nav-sources]')->attr('href'));

        $this->client->request('GET', '/admin/integrations/google-drive');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/integrations/google-drive', [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Marta es responsable de DIR: la vinculación de COM no existe para ella,
     * ni en el listado ni al operar sobre ella, con o sin token.
     */
    #[DataProvider('actions')]
    public function testAManagerOfAnotherDepartmentGets404OnAForeignMapping(string $action): void
    {
        $this->linkFolder();
        $this->logInAs('marta@empresa.es');

        $crawler = $this->client->request('GET', '/documents/sources');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-test=mapping-row]'));

        $this->client->request('POST', '/documents/sources/'.self::MAPPING.'/'.$action, ['_token' => 'cualquiera']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('active', $this->mappingRow()['status']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function actions(): iterable
    {
        foreach (['sync', 'pause', 'resume', 'adopt', 'unlink'] as $action) {
            yield $action => [$action];
        }
    }

    public function testTheDetailPanelOfAForeignMappingIsEmpty(): void
    {
        $this->linkFolder();
        $this->logInAs('marta@empresa.es');

        $crawler = $this->liveComponent('FolderMappingTable', ['expanded' => self::MAPPING])->render()->crawler();

        self::assertCount(0, $crawler->filter('[data-test=mapping-row]'));
        self::assertCount(0, $crawler->filter('[data-test=file-row]'));
    }

    public function testLinkingIntoAForeignDepartmentIsForbidden(): void
    {
        $this->registerConnection();
        $this->logInAs('marta@empresa.es');
        $crawler = $this->client->request('GET', '/documents/sources');
        $token = (string) $crawler->filter('[data-test=link-form] input[name=_token]')->attr('value');

        $this->client->request('POST', '/documents/sources/link', ['_token' => $token, 'department_id' => self::COM, 'folder' => self::FOLDER]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT count(*) FROM folder_department_mappings'));
    }

    public function testActionsRequireAValidCsrfToken(): void
    {
        $this->linkFolder();
        $this->logInAs('carlos@empresa.es');

        $this->client->request('POST', '/documents/sources/'.self::MAPPING.'/pause', ['_token' => 'falso']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('active', $this->mappingRow()['status']);
    }
}
