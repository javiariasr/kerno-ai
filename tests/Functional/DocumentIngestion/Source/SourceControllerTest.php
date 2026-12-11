<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion\Source;

use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Flujo de un responsable en /documents/sources y su efecto en /documents.
 */
final class SourceControllerTest extends SourceWebTestCase
{
    public function testWithoutConnectionTheManagerIsToldToAskTheAdmin(): void
    {
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->client->request('GET', '/documents/sources');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-test=no-connection]'));
        self::assertCount(0, $crawler->filter('[data-test=link-form]'));
        self::assertCount(1, $crawler->filter('[data-test=no-mappings]'));
    }

    public function testLinkingByUrlShowsTheFolderAndQueuesTheFirstSync(): void
    {
        $this->registerConnection();
        $this->logInAs('carlos@empresa.es');
        $crawler = $this->client->request('GET', '/documents/sources');
        self::assertSame(self::PRINCIPAL, $crawler->filter('[data-test=principal-email]')->text());

        $this->link('https://drive.google.com/drive/u/0/folders/'.self::FOLDER.'?usp=sharing');

        self::assertResponseRedirects('/documents/sources', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert.is-success', 'Carpeta «'.self::FOLDER_NAME.'» vinculada');
        $row = $crawler->filter('[data-test=mapping-row]');
        self::assertCount(1, $row);
        self::assertSame(self::FOLDER_NAME.' ↗', $row->filter('[data-test=folder-name]')->text());
        self::assertSame('https://drive.google.com/drive/folders/'.self::FOLDER, $row->filter('[data-test=folder-name]')->attr('href'));
        self::assertSame('Carlos', $row->filter('[data-test=owner]')->text());
        self::assertSame('En cola', $row->filter('[data-test=sync-status]')->text());
        self::assertSame('delay(3000)|$render', $crawler->filter('[data-live-name-value=FolderMappingTable]')->attr('data-poll'));

        $mapping = $this->connection()->fetchAssociative('SELECT * FROM folder_department_mappings');
        self::assertIsArray($mapping);
        self::assertSame(self::FOLDER, $mapping['remote_folder_id']);
        self::assertSame(self::COM, $mapping['department_id']);
        self::assertCount(1, $this->syncQueue->syncs);
        $run = $this->connection()->fetchAssociative('SELECT trigger_type, requested_by FROM source_sync_runs');
        self::assertSame(['trigger_type' => 'manual', 'requested_by' => self::CARLOS], $run);
    }

    public function testASharedDriveFolderIsMarkedAsSuch(): void
    {
        $this->remote->addFolder('1FolderUnidadCompartida', 'Ofertas 2027', '0AUnidadComercial');
        $this->registerConnection();
        $this->logInAs('carlos@empresa.es');

        $this->link('1FolderUnidadCompartida');

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert.is-success', '«Ofertas 2027» (unidad compartida) vinculada');
        self::assertCount(1, $crawler->filter('[data-test=shared-drive]'));
    }

    public function testAFolderThatIsNotSharedExplainsWhatToDo(): void
    {
        $this->registerConnection();
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->link('https://drive.google.com/drive/folders/1CarpetaSinCompartir');

        self::assertResponseStatusCodeSame(422);
        $error = $crawler->filter('[data-test=error]')->text();
        self::assertStringContainsString('Compártela en Drive con '.self::PRINCIPAL, $error);
        self::assertSame('https://drive.google.com/drive/folders/1CarpetaSinCompartir', $crawler->filter('input[name=folder]')->attr('value'));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT count(*) FROM folder_department_mappings'));
    }

    public function testAnUnrecognisedReferenceIsRejected(): void
    {
        $this->registerConnection();
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->link('https://example.com/drive/folders/'.self::FOLDER);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Pega la URL de la carpeta', $crawler->filter('[data-test=error]')->text());
    }

    public function testTheSameFolderCannotBeLinkedTwice(): void
    {
        $this->linkFolder();
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->link(self::FOLDER);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('ya está vinculada', $crawler->filter('[data-test=error]')->text());
    }

    public function testSyncNowImportsTheFolderAndShowsTheCounters(): void
    {
        $this->linkFolder();
        $this->put('1Oferta', 'Oferta.pdf', '%PDF-1.7 oferta');
        $this->put('1Tarifas', 'Tarifas Drive.pdf', '%PDF-1.7 tarifas drive');
        $this->put('1Foto', 'Foto.png', 'png', mimeType: 'image/png');
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->act('sync');
        self::assertSelectorTextContains('.alert.is-success', 'Sincronización de «'.self::FOLDER_NAME.'» en cola');
        self::assertCount(0, $crawler->filter('[data-test=action-sync]'), 'sin segundo botón mientras sincroniza');
        $this->runSyncs();

        $crawler = $this->client->request('GET', '/documents/sources');
        $row = $crawler->filter('[data-test=mapping-row]');
        self::assertSame('succeeded', $row->filter('[data-test=sync-status]')->attr('data-sync-status'));
        self::assertStringContainsString('vistos 3 · nuevos 3 · cambiados 0 · sin cambios 0 · eliminados 0 · omitidos 1 · duplicados 0', (string) preg_replace('/\s+/', ' ', $row->filter('[data-test=counters]')->text()));
        self::assertCount(1, $row->filter('[data-test=action-sync]'));
    }

    public function testAFailedSyncShowsItsErrorWithoutSecrets(): void
    {
        $this->linkFolder();
        $this->remote->failListing(RemoteSourceUnavailable::because('HTTP 503 con Bearer ya29.token-filtrado'));
        $this->logInAs('carlos@empresa.es');
        $this->act('sync');
        $this->runSyncs();

        $crawler = $this->client->request('GET', '/documents/sources');

        $error = $crawler->filter('[data-test=sync-error]')->text();
        self::assertStringContainsString('HTTP 503', $error);
        self::assertStringNotContainsString('ya29.token-filtrado', (string) $this->client->getResponse()->getContent());
    }

    public function testPauseAndResume(): void
    {
        $this->linkFolder();
        $this->logInAs('carlos@empresa.es');

        $crawler = $this->act('pause');
        self::assertSame('paused', $this->mappingRow()['status']);
        self::assertSame('paused', $crawler->filter('[data-test=mapping-row]')->attr('data-status'));
        self::assertCount(0, $crawler->filter('[data-test=action-sync]'));
        self::assertCount(0, $crawler->filter('[data-test=action-pause]'));

        $this->act('resume');
        self::assertSame('active', $this->mappingRow()['status']);
    }

    /**
     * D13: si Carlos deja de poder gestionar COM, la vinculación se
     * suspende; Lucía la asume y vuelve a sincronizar en su nombre.
     */
    public function testAnotherManagerAdoptsASuspendedMapping(): void
    {
        $this->linkFolder();
        $this->logInAs('lucia@empresa.es');
        $crawler = $this->client->request('GET', '/documents/sources');
        self::assertCount(1, $crawler->filter('[data-test=action-adopt]'), 'Lucía no es la propietaria');

        $this->dispatch(new DeactivateUser(self::admin(), self::CARLOS));
        $this->act('sync');
        $this->runSyncs();
        $crawler = $this->client->request('GET', '/documents/sources');
        $row = $crawler->filter('[data-test=mapping-row]');
        self::assertSame('suspended', $row->attr('data-status'));
        self::assertStringContainsString('Otro responsable debe asumirla', $row->filter('[data-test=suspension-reason]')->text());
        self::assertCount(0, $row->filter('[data-test=action-sync]'));

        $crawler = $this->act('adopt');
        self::assertSame('active', $this->mappingRow()['status']);
        self::assertSame(self::LUCIA, $this->mappingRow()['owner_id']);
        self::assertSame('Lucía', $crawler->filter('[data-test=owner]')->text());
        self::assertCount(0, $crawler->filter('[data-test=action-adopt]'));
    }

    public function testUnlinkingWarnsAndDeletesTheImportedDocuments(): void
    {
        $this->linkFolder();
        $this->put('1Oferta', 'Oferta.pdf', '%PDF-1.7 oferta');
        $this->logInAs('carlos@empresa.es');
        $this->act('sync');
        $this->runSyncs();
        $documentId = $this->documentIdOf('1Oferta');

        $crawler = $this->client->request('GET', '/documents/sources');
        self::assertStringContainsString('Se borrarán los 1 documentos importados', $crawler->filter('[data-test=unlink]')->text());

        $crawler = $this->act('unlink');

        self::assertSelectorTextContains('.alert.is-success', 'desvinculada');
        self::assertCount(0, $crawler->filter('[data-test=mapping-row]'));
        self::assertSame('deleted', $this->documentStatus($documentId));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT count(*) FROM folder_department_mappings'));
    }

    public function testDriveDocumentsShowTheirOriginAndCannotBeDeletedByHand(): void
    {
        $this->linkFolder();
        $this->put('1Oferta', 'Oferta.pdf', '%PDF-1.7 oferta');
        $this->logInAs('carlos@empresa.es');
        $this->act('sync');
        $this->runSyncs();
        $documentId = $this->documentIdOf('1Oferta');

        $crawler = $this->client->request('GET', '/documents');
        $sources = $crawler->filter('[data-test=document-row]')->each(static fn (Crawler $row): array => [
            $row->filter('a')->first()->text(),
            $row->filter('[data-test=source]')->attr('data-source'),
            $row->filter('[data-test=remote-link]')->count() > 0 ? $row->filter('[data-test=remote-link]')->attr('href') : null,
        ]);
        self::assertContains(['Oferta.pdf', 'google_drive', 'https://drive.google.com/file/d/1Oferta/view'], $sources);
        self::assertContains(['Tarifas 2027.pdf', 'upload', null], $sources);
        $link = $crawler->filter('[data-test=remote-link]');
        self::assertSame('_blank', $link->attr('target'));
        self::assertSame('noopener noreferrer', $link->attr('rel'));

        $crawler = $this->client->request('GET', '/documents/'.$documentId);
        self::assertStringContainsString('Google Drive', $crawler->filter('[data-test=source]')->text());
        self::assertCount(0, $crawler->filter('[data-test=delete]'));
        self::assertCount(1, $crawler->filter('[data-test=managed-at-source]'));
        self::assertCount(0, $crawler->filter('[data-test=reprocess]'), 'en cola: aún no se puede reprocesar');

        // Aunque se fuerce el envío, el caso de uso lo rechaza.
        $this->client->request('POST', '/documents/'.$documentId.'/delete', ['_token' => $this->deleteTokenFor($documentId)]);
        self::assertResponseRedirects('/documents/'.$documentId, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert.is-error', 'se gestiona desde su carpeta vinculada');
        self::assertNotSame('deleted', $this->documentStatus($documentId));

        // Un documento subido a mano conserva su botón de borrar.
        $crawler = $this->client->request('GET', '/documents/'.self::COM_DOCUMENT);
        self::assertCount(1, $crawler->filter('[data-test=delete]'));
        self::assertSame('upload', $this->connection()->fetchOne('SELECT source FROM documents WHERE id = ?', [self::COM_DOCUMENT]));
    }

    public function testReprocessStaysAvailableForDriveDocuments(): void
    {
        $this->linkFolder();
        $this->put('1Oferta', 'Oferta.pdf', '%PDF-1.7 oferta');
        $this->logInAs('carlos@empresa.es');
        $this->act('sync');
        $this->runSyncs();
        $documentId = $this->documentIdOf('1Oferta');
        $this->index($documentId);

        $crawler = $this->client->request('GET', '/documents/'.$documentId);

        self::assertCount(1, $crawler->filter('[data-test=reprocess]'));
        self::assertCount(0, $crawler->filter('[data-test=delete]'));
    }

    private function link(string $folder): Crawler
    {
        $crawler = $this->client->request('GET', '/documents/sources');
        $token = (string) $crawler->filter('[data-test=link-form] input[name=_token]')->attr('value');

        return $this->client->request('POST', '/documents/sources/link', [
            '_token' => $token,
            'department_id' => self::COM,
            'folder' => $folder,
        ]);
    }

    /**
     * La ficha de un documento de Drive no pinta el formulario de borrado:
     * el token se genera en la sesión del cliente, como lo haría la ficha,
     * para probar que el servidor también lo rechaza.
     */
    private function deleteTokenFor(string $documentId): string
    {
        $request = $this->client->getRequest();
        $requestStack = self::getContainer()->get('request_stack');
        $manager = self::getContainer()->get('security.csrf.token_manager');
        \assert($requestStack instanceof RequestStack && $manager instanceof CsrfTokenManagerInterface);

        $requestStack->push($request);
        try {
            $token = $manager->getToken('document-delete-'.$documentId)->getValue();
            $request->getSession()->save();
        } finally {
            $requestStack->pop();
        }

        return $token;
    }
}
