<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Source\ImportRemoteFile;
use App\DocumentIngestion\Application\Source\LinkFolder;
use App\DocumentIngestion\Application\Source\RegisterSourceConnection;
use App\DocumentIngestion\Application\Source\RequestSourceSync;
use App\DocumentIngestion\Application\Source\SyncFolderBinding;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFingerprint;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\Shared\Application\Id\IdGenerator;
use App\Tests\Integration\DocumentIngestion\Application\DocumentApplicationTestCase;
use App\Tests\Support\DocumentIngestion\InMemoryRemoteDocumentSource;
use App\Tests\Support\DocumentIngestion\RecordingSourceSyncQueue;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Casos de uso de la sincronización a través de los buses reales, con un
 * proveedor remoto en memoria y la cola de sincronización grabada.
 *
 * Hay una conexión registrada por un administrador y la carpeta FOLDER
 * vinculada al departamento comercial por su responsable.
 */
abstract class SourceApplicationTestCase extends DocumentApplicationTestCase
{
    protected const string ADMIN_USER = '019b2000-0000-7000-8000-0000000000a9';
    protected const string OTHER_COMMERCIAL_MANAGER = '019b2000-0000-7000-8000-0000000000b4';
    protected const string CONNECTION = '019b2000-0000-7000-8000-0000000000c1';
    protected const string MAPPING = '019b2000-0000-7000-8000-0000000000e1';
    protected const string FOLDER = '1FolderComercial';
    protected const string ENCRYPTED = 'v1:Y2lmcmFkbw==';

    protected InMemoryRemoteDocumentSource $remote;
    protected RecordingSourceSyncQueue $syncQueue;

    private MessageBusInterface $bus;
    private IdGenerator $ids;
    private int $processedImports = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $remote = $container->get(InMemoryRemoteDocumentSource::class);
        $syncQueue = $container->get(RecordingSourceSyncQueue::class);
        $bus = $container->get('ingestion.bus');
        $ids = $container->get(IdGenerator::class);
        \assert($remote instanceof InMemoryRemoteDocumentSource && $syncQueue instanceof RecordingSourceSyncQueue);
        \assert($bus instanceof MessageBusInterface && $ids instanceof IdGenerator);
        $this->remote = $remote;
        $this->syncQueue = $syncQueue;
        $this->bus = $bus;
        $this->ids = $ids;
        $this->remote->reset();
        $this->syncQueue->reset();

        $this->registerUser(self::ADMIN_USER, 'admin.kerno@empresa.es', [], 'ROLE_ADMIN');
        $this->registerUser(self::OTHER_COMMERCIAL_MANAGER, 'otra.jefa.comercial@empresa.es', [self::COMMERCIAL], 'ROLE_MANAGER');
        $this->remote->addFolder(self::FOLDER, 'Comercial - Ofertas');
        $this->dispatch(new RegisterSourceConnection($this->contextOf(self::ADMIN_USER), self::CONNECTION, 'google_drive', 'Drive de la empresa', self::ENCRYPTED, 'kerno-sync@kerno.iam.gserviceaccount.com'));
        $this->dispatch(new LinkFolder($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING, self::CONNECTION, self::COMMERCIAL, self::FOLDER));
        $this->events->clear();
    }

    /**
     * Archivo en el proveedor con la huella que daría Drive (md5 del
     * contenido) o la indicada.
     */
    protected function put(
        string $id,
        string $name,
        string $content,
        string $folder = self::FOLDER,
        string $mimeType = 'application/pdf',
        ?int $sizeBytes = null,
        ?string $revision = null,
        ?DocumentFormat $exportFormat = null,
    ): void {
        $this->remote->putFile($folder, new RemoteFile(
            new RemoteId($id),
            new FileName($name),
            $mimeType,
            null !== $exportFormat ? null : ($sizeBytes ?? \strlen($content)),
            null === $revision ? RemoteFingerprint::md5(md5($content)) : RemoteFingerprint::revision($revision),
            new \DateTimeImmutable('2026-12-01 10:00:00 UTC'),
            $exportFormat,
        ), $content);
    }

    protected static function pdf(string $text): string
    {
        return "%PDF-1.7\n".$text;
    }

    /**
     * Pide una sincronización y la ejecuta como el worker; devuelve el id de
     * la ejecución.
     */
    protected function requestSync(): string
    {
        $runId = $this->ids->next();
        $this->dispatch(new RequestSourceSync(self::MAPPING, $runId, 'cli'));

        return $runId;
    }

    protected function runPendingSyncs(): void
    {
        while (null !== ($message = array_shift($this->syncQueue->syncs))) {
            $this->handle($message, 'async_source_sync');
        }
    }

    /**
     * Procesa las importaciones en cola que aún no se procesaron.
     */
    protected function runPendingImports(): void
    {
        while ($this->processedImports < \count($this->syncQueue->imports)) {
            $this->handle($this->syncQueue->imports[$this->processedImports++], 'async_source_import');
        }
    }

    /**
     * Escaneo completo con sus importaciones.
     */
    protected function sync(): string
    {
        $runId = $this->requestSync();
        $this->runPendingSyncs();
        $this->runPendingImports();

        return $runId;
    }

    protected function handle(SyncFolderBinding|ImportRemoteFile $message, string $transport): void
    {
        try {
            $this->bus->dispatch($message, [new ReceivedStamp($transport)]);
        } catch (HandlerFailedException $e) {
            throw $e->getWrappedExceptions()[array_key_first($e->getWrappedExceptions())] ?? $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function syncRun(string $runId): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM source_sync_runs WHERE id = ?', [$runId]);
        self::assertIsArray($row, 'no existe la ejecución '.$runId);

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function tracked(string $externalId): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM tracked_remote_files WHERE external_id = ?', [$externalId]);

        return false === $row ? null : $row;
    }

    protected function trackedStatus(string $externalId): ?string
    {
        $status = $this->tracked($externalId)['status'] ?? null;

        return \is_string($status) ? $status : null;
    }

    /**
     * Documento no borrado importado desde el archivo remoto.
     *
     * @return array<string, mixed>|null
     */
    protected function documentOf(string $externalId): ?array
    {
        $row = $this->connection->fetchAssociative("SELECT * FROM documents WHERE external_id = ? AND status <> 'deleted'", [$externalId]);

        return false === $row ? null : $row;
    }

    protected function documentIdOf(string $externalId): string
    {
        $id = $this->documentOf($externalId)['id'] ?? null;
        self::assertIsString($id, 'no hay documento para '.$externalId);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapping(): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM folder_department_mappings WHERE id = ?', [self::MAPPING]);
        self::assertIsArray($row);

        return $row;
    }

    protected function countRows(string $sql, mixed ...$params): int
    {
        $count = $this->connection->fetchOne($sql, array_values($params));
        \assert(is_numeric($count));

        return (int) $count;
    }
}
