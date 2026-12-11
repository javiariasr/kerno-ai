<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion\Source;

use App\DocumentIngestion\Application\Source\LinkFolder;
use App\DocumentIngestion\Application\Source\RegisterSourceConnection;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFingerprint;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\Tests\Functional\DocumentIngestion\DocumentWebTestCase;
use App\Tests\Support\DocumentIngestion\InMemoryRemoteDocumentSource;
use App\Tests\Support\DocumentIngestion\RecordingSourceSyncQueue;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Datos de DocumentWebTestCase más Lucía (ROLE_MANAGER, COM), una carpeta
 * de Drive con id FOLDER y, si se pide, la conexión y la vinculación de COM
 * a nombre de Carlos.
 */
abstract class SourceWebTestCase extends DocumentWebTestCase
{
    protected const string LUCIA = '019b0a3c-0000-7000-8000-0000000000a4';
    protected const string CONNECTION = '019b0a3c-0000-7000-8000-0000000000c1';
    protected const string MAPPING = '019b0a3c-0000-7000-8000-0000000000e1';
    protected const string FOLDER = '1FolderComercialAbc';
    protected const string FOLDER_NAME = 'Comercial - Ofertas';
    protected const string PRINCIPAL = 'kerno-sync@kerno-test.iam.gserviceaccount.com';

    protected InMemoryRemoteDocumentSource $remote;
    protected RecordingSourceSyncQueue $syncQueue;
    private int $processedImports = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $remote = self::getContainer()->get(InMemoryRemoteDocumentSource::class);
        $syncQueue = self::getContainer()->get(RecordingSourceSyncQueue::class);
        \assert($remote instanceof InMemoryRemoteDocumentSource && $syncQueue instanceof RecordingSourceSyncQueue);
        $this->remote = $remote;
        $this->syncQueue = $syncQueue;
        $this->remote->reset();
        $this->syncQueue->reset();
        $this->remote->addFolder(self::FOLDER, self::FOLDER_NAME);

        $this->dispatch(new RegisterUser(self::admin(), self::LUCIA, 'lucia@empresa.es', 'Lucía', 'ROLE_MANAGER', self::PASSWORD, [self::COM]));
    }

    protected function registerConnection(): void
    {
        $this->dispatch(new RegisterSourceConnection($this->contextOf(self::ADMIN), self::CONNECTION, 'google_drive', 'Drive de la empresa', 'v1:Y2lmcmFkby1kZS1wcnVlYmE=', self::PRINCIPAL));
    }

    protected function linkFolder(): void
    {
        $this->registerConnection();
        $this->dispatch(new LinkFolder($this->contextOf(self::CARLOS), self::MAPPING, self::CONNECTION, self::COM, self::FOLDER));
    }

    protected function put(string $id, string $name, string $content, string $folder = self::FOLDER, string $mimeType = 'application/pdf'): void
    {
        $this->remote->putFile($folder, new RemoteFile(
            new RemoteId($id),
            new FileName($name),
            $mimeType,
            \strlen($content),
            RemoteFingerprint::md5(md5($content)),
            new \DateTimeImmutable('2026-12-01 10:00:00 UTC'),
        ), $content);
    }

    /**
     * Ejecuta como el scheduler los escaneos y las importaciones en cola.
     */
    protected function runSyncs(): void
    {
        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);
        while (null !== ($message = array_shift($this->syncQueue->syncs))) {
            $bus->dispatch($message, [new ReceivedStamp('async_source_sync')]);
        }
        while ($this->processedImports < \count($this->syncQueue->imports)) {
            $bus->dispatch($this->syncQueue->imports[$this->processedImports++], [new ReceivedStamp('async_source_import')]);
        }
    }

    protected function contextOf(string $userId): SecurityContext
    {
        $provider = self::getContainer()->get(SecurityContextProvider::class);
        \assert($provider instanceof SecurityContextProvider);

        return $provider->forUser($userId);
    }

    /**
     * Token CSRF real del formulario de una acción, tal como lo pinta la
     * tabla de vinculaciones.
     */
    protected function actionToken(string $action, string $mappingId = self::MAPPING): string
    {
        $crawler = $this->client->request('GET', '/documents/sources');
        self::assertResponseIsSuccessful();
        $input = $crawler->filter(\sprintf('form[action="/documents/sources/%s/%s"] input[name="_token"]', $mappingId, $action));
        self::assertCount(1, $input, 'no hay botón '.$action);

        return (string) $input->attr('value');
    }

    protected function act(string $action, string $mappingId = self::MAPPING): Crawler
    {
        $this->client->request('POST', \sprintf('/documents/sources/%s/%s', $mappingId, $action), ['_token' => $this->actionToken($action, $mappingId)]);
        self::assertResponseRedirects('/documents/sources', 303);

        return $this->client->followRedirect();
    }

    /**
     * @return array<string, mixed>
     */
    protected function mappingRow(string $mappingId = self::MAPPING): array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM folder_department_mappings WHERE id = ?', [$mappingId]);
        self::assertIsArray($row);

        return $row;
    }

    protected function documentIdOf(string $externalId): string
    {
        $id = $this->connection()->fetchOne("SELECT id FROM documents WHERE external_id = ? AND status <> 'deleted'", [$externalId]);
        self::assertIsString($id, 'no hay documento para '.$externalId);

        return $id;
    }
}
