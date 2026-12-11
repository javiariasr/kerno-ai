<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion;

use App\DocumentIngestion\Application\Query\GetDocument;
use App\DocumentIngestion\Application\Source\LinkFolder;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\Exception\DocumentNotFound;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFingerprint;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceConnectionRepository;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleDriveDocumentSource;
use App\Shared\Infrastructure\Bus\MessengerQueryBus;
use App\Tests\Functional\DocumentIngestion\Source\SourceWebTestCase;
use App\Tests\Integration\AuditCompliance\AuditLogRows;
use App\Tests\Support\DocumentIngestion\DoclingFixture;
use App\Tests\Support\DocumentIngestion\FakeDocumentExtractor;
use App\Tests\Support\DocumentIngestion\FakeEmbeddingGenerator;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Criterios de aceptación del Hito 2B de principio a fin sobre PostgreSQL:
 * una carpeta de Drive con 50 archivos en tres niveles se sincroniza desde
 * /documents/sources, se procesa con los workers en memoria y se mantiene al
 * día ante cambios, renombrados, borrados, cortes del listado y otro
 * departamento con su propia carpeta.
 *
 * Drive se sustituye por InMemoryRemoteDocumentSource (con el límite de
 * exportación del adaptador real), Docling por las respuestas grabadas de
 * tests/Fixtures/Docling y Ollama por vectores deterministas.
 */
final class Hito2BAcceptanceTest extends SourceWebTestCase
{
    private const string SUB_2026 = self::FOLDER.'/2026';
    private const string SUB_2027 = self::FOLDER.'/2027';
    private const string SUB_DEEP = self::FOLDER.'/2027/Clientes';
    private const string OUTSIDE = '1CarpetaFueraDeLaVinculacion';
    private const string DIR_FOLDER = '1FolderDireccion';
    private const string DIR_MAPPING = '019b0a3c-0000-7000-8000-0000000000e2';

    /** Formato => fichero de tests/Fixtures/Docling/source y respuesta grabada. */
    private const array SOURCES = [
        'pdf' => ['propuesta-texto.pdf', 'pdf-texto'],
        'docx' => ['procedimiento.docx', 'docx'],
        'xlsx' => ['tarifas.xlsx', 'xlsx'],
        'pptx' => ['presentacion.pptx', 'pptx'],
    ];

    private const array NATIVE_MIME_TYPES = [
        'docx' => 'application/vnd.google-apps.document',
        'xlsx' => 'application/vnd.google-apps.spreadsheet',
        'pptx' => 'application/vnd.google-apps.presentation',
    ];

    private int $processed = 0;
    private int $unique = 0;

    /** @var array<string, string> id remoto => contenido */
    private array $contents = [];

    public function testHito2BFromDriveFolderToIndexedDocuments(): void
    {
        $this->linkFolder();
        $this->processed = \count($this->queue()->messages);
        $this->buildFolderOf50Files();

        // 1. Primera sincronización desde la interfaz, como el responsable.
        $this->logInAs('carlos@empresa.es');
        $this->act('sync');
        $firstRun = $this->latestRunId();
        $this->runSyncs();

        self::assertSame(
            ['status' => 'succeeded', 'files_seen' => 50, 'files_new' => 50, 'files_changed' => 0, 'files_unchanged' => 0, 'files_removed' => 0, 'files_skipped' => 4, 'files_duplicate' => 0],
            $this->runCounters($firstRun),
            'En el escaneo se omiten el acceso directo, la imagen, el zip y el PDF de 60 MB.',
        );
        self::assertSame(
            ['duplicate' => 1, 'skipped_export_too_large' => 1, 'skipped_too_large' => 1, 'skipped_unsupported' => 3, 'tracked' => 44],
            $this->trackedByStatus(),
            'Al importar se detectan el duplicado por hash y la hoja de cálculo que exporta más de 10 MB.',
        );
        self::assertCount(46, $this->remote->downloads, 'Se descargan las 44 importables, el duplicado y la hoja demasiado grande.');
        self::assertNotContains('1Grande', $this->remote->downloads, 'El de 60 MB se descarta por su tamaño declarado.');
        self::assertNotContains('1Atajo', $this->remote->downloads, 'Los accesos directos no se siguen.');

        $documents = $this->driveDocuments();
        self::assertCount(44, $documents);
        self::assertSame(['pending'], array_values(array_unique(array_column($documents, 'status'))));
        self::assertSame([1], array_values(array_unique(array_column($documents, 'generation'))));
        self::assertSame([self::CARLOS], array_values(array_unique(array_column($documents, 'uploaded_by'))), 'D13: en nombre del propietario.');
        self::assertSame(['docx' => 12, 'pdf' => 16, 'pptx' => 7, 'xlsx' => 9], $this->formats($documents));

        // Los workers procesan los 44 documentos.
        $this->processPending();
        self::assertSame(['indexed'], array_values(array_unique(array_column($this->driveDocuments(), 'status'))));
        foreach ($this->driveDocuments() as $document) {
            self::assertGreaterThan(0, $document['chunk_count'], (string) $document['original_filename']);
        }
        self::assertSame(44, $this->number("SELECT count(DISTINCT c.document_id) FROM document_chunks c JOIN documents d ON d.id = c.document_id WHERE d.source = 'google_drive'"));

        $crawler = $this->client->request('GET', '/documents/sources');
        $row = $crawler->filter('[data-test=mapping-row]');
        self::assertSame('succeeded', $row->filter('[data-test=sync-status]')->attr('data-sync-status'));
        self::assertSame('6 con incidencias', trim($row->filter('[data-test=toggle-files]')->text()), 'el duplicado y los 5 omitidos');
        $crawler = $this->client->request('GET', '/documents');
        self::assertStringStartsWith('45 documentos', $crawler->filter('[data-test=total]')->text(), '44 de Drive y el subido a mano.');
        $uploads = AuditLogRows::all($this->connection(), 'DOCUMENT_UPLOADED');
        self::assertCount(44, array_filter($uploads, static fn (array $r): bool => 'google_drive' === $r['metadata']['source']));

        // 2. Segunda sincronización sin cambios: ni descargas ni procesamiento.
        $downloads = \count($this->remote->downloads);
        $messages = \count($this->queue()->messages);
        $this->act('sync');
        $secondRun = $this->latestRunId();
        $this->runSyncs();
        self::assertSame(
            ['status' => 'succeeded', 'files_seen' => 50, 'files_new' => 0, 'files_changed' => 0, 'files_unchanged' => 50, 'files_removed' => 0, 'files_skipped' => 5, 'files_duplicate' => 1],
            $this->runCounters($secondRun),
            'Omitidos y duplicados cuentan los archivos que siguen en ese estado; en la primera pasada se descubrieron al importar.',
        );
        self::assertCount($downloads, $this->remote->downloads);
        self::assertCount($messages, $this->queue()->messages);

        // 3a. Un XLSX modificado en Drive: misma ficha, generación 2 y sus
        // fragmentos siguen respondiendo hasta que los nuevos los sustituyen.
        $xlsx = $this->documentIdOf('1Xlsx01');
        $oldChunks = $this->chunkIds($xlsx);
        $this->putBinary('xlsx', '1Xlsx01', 'Tarifas 01.xlsx', self::SUB_2026);
        // 3b. Un PDF renombrado en Drive, con el mismo contenido.
        $pdf = $this->documentIdOf('1Pdf01');
        $this->put('1Pdf01', 'Propuesta Cliente Norte.pdf', $this->contents['1Pdf01'], self::SUB_2026);
        $this->act('sync');
        $thirdRun = $this->latestRunId();
        $this->runSyncs();

        self::assertSame(2, $this->runCounters($thirdRun)['files_changed']);
        self::assertSame($xlsx, $this->documentIdOf('1Xlsx01'), 'mismo documento');
        self::assertSame(2, $this->number('SELECT generation FROM documents WHERE id = ?', [$xlsx]));
        self::assertSame($oldChunks, $this->chunkIds($xlsx), 'sin hueco: los fragmentos anteriores siguen hasta reprocesar');
        self::assertSame(2, $this->number('SELECT generation FROM documents WHERE id = ?', [$pdf]));
        $embedded = \count($this->embedder()->received);
        $this->processPending();
        $newChunks = $this->chunkIds($xlsx);
        self::assertNotEmpty($newChunks);
        self::assertSame([], array_intersect($oldChunks, $newChunks), 'los fragmentos se sustituyen, no se acumulan');
        self::assertSame('indexed', $this->documentStatus($xlsx));
        self::assertSame('Propuesta Cliente Norte.pdf', $this->connection()->fetchOne('SELECT original_filename FROM documents WHERE id = ?', [$pdf]));
        self::assertSame(['Propuesta Cliente Norte.pdf'], $this->connection()->fetchFirstColumn("SELECT DISTINCT metadata->>'file_name' FROM document_chunks WHERE document_id = ?", [$pdf]));
        $texts = array_merge(...\array_slice($this->embedder()->received, $embedded));
        self::assertNotEmpty(array_filter($texts, static fn (string $t): bool => str_starts_with($t, "Documento: Propuesta Cliente Norte.pdf\n")));
        self::assertSame([], array_filter($texts, static fn (string $t): bool => str_starts_with($t, 'Documento: Propuesta 01.pdf')));

        // 4. Uno borrado en Drive y otro sacado de la carpeta vinculada.
        $deleted = $this->documentIdOf('1Docx01');
        $moved = $this->documentIdOf('1Pptx01');
        self::assertTrue($this->storage()->exists($this->originalKey($deleted, 'docx')));
        $this->remote->removeFile('1Docx01');
        $this->remote->addFolder(self::OUTSIDE, 'Archivo');
        $this->put('1Pptx01', 'Presentación 01.pptx', $this->contents['1Pptx01'], self::OUTSIDE, DocumentFormat::Pptx->mimeType());
        $this->act('sync');
        $fourthRun = $this->latestRunId();
        $this->runSyncs();
        self::assertSame(2, $this->runCounters($fourthRun)['files_removed']);
        foreach ([[$deleted, 'docx'], [$moved, 'pptx']] as [$id, $format]) {
            self::assertSame('deleted', $this->documentStatus($id));
            self::assertSame(0, $this->number('SELECT count(*) FROM document_chunks WHERE document_id = ?', [$id]));
            self::assertFalse($this->storage()->exists($this->originalKey($id, $format)), 'sin fichero físico');
        }
        self::assertSame(['deleted_at_source', 'deleted_at_source'], array_map(static fn (array $r): mixed => $r['metadata']['reason'], AuditLogRows::all($this->connection(), 'DOCUMENT_REMOVED_AT_SOURCE')));

        // 5. Corte a mitad del listado (D19): la ejecución falla y no se
        // borra nada aunque falten archivos en lo listado.
        $active = $this->number("SELECT count(*) FROM documents WHERE source = 'google_drive' AND status <> 'deleted'");
        $chunks = $this->number('SELECT count(*) FROM document_chunks');
        $this->remote->failListing(RemoteSourceUnavailable::because('Drive devolvió 503 en la página 2'), after: 20);
        $this->act('sync');
        $cutRun = $this->latestRunId();
        $this->runSyncs();
        $this->remote->failListing(null);
        self::assertSame('failed', $this->runCounters($cutRun)['status']);
        self::assertSame(0, $this->runCounters($cutRun)['files_removed']);
        self::assertSame($active, $this->number("SELECT count(*) FROM documents WHERE source = 'google_drive' AND status <> 'deleted'"));
        self::assertSame($chunks, $this->number('SELECT count(*) FROM document_chunks'));
        $crawler = $this->client->request('GET', '/documents/sources');
        self::assertStringContainsString('503', $crawler->filter('[data-test=sync-error]')->text());

        // 6. Dirección vincula su propia carpeta: ninguna de las dos ve los
        // documentos ni los fragmentos de la otra.
        $this->remote->addFolder(self::DIR_FOLDER, 'Dirección - Planes');
        $this->putBinary('pdf', '1DirPlan', 'Plan confidencial.pdf', self::DIR_FOLDER);
        $this->dispatch(new LinkFolder($this->contextOf(self::MARTA), self::DIR_MAPPING, self::CONNECTION, self::DIR, self::DIR_FOLDER));
        $this->switchTo('marta@empresa.es');
        $this->act('sync', self::DIR_MAPPING);
        $this->runSyncs();
        $this->processPending();
        $dirDocument = $this->documentIdOf('1DirPlan');
        self::assertSame('indexed', $this->documentStatus($dirDocument));

        $crawler = $this->client->request('GET', '/documents');
        self::assertSame(['Plan confidencial.pdf', 'Plan estratégico.pdf'], $this->fileNames($crawler->filter('[data-test=document-row] td:first-child a')->each(static fn ($a): string => $a->text())));
        self::assertCount(1, $this->client->request('GET', '/documents/sources')->filter('[data-test=mapping-row]'));
        $this->client->request('GET', '/documents/'.$xlsx);
        self::assertResponseStatusCodeSame(404);

        $this->switchTo('carlos@empresa.es');
        $this->client->request('GET', '/documents');
        self::assertStringNotContainsString('Plan confidencial', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/documents/'.$dirDocument);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/documents/sources/'.self::DIR_MAPPING.'/sync', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        try {
            $this->queryBus()->ask(new GetDocument($this->contextOf(self::CARLOS), $dirDocument));
            self::fail('Carlos no debe obtener el documento de Dirección.');
        } catch (DocumentNotFound) {
        }

        // La consulta vectorial que usará el Hito 3 prefiltra por
        // department_id antes de ordenar por similitud: con el vector exacto
        // de un fragmento de Dirección, Comercial no lo recupera.
        $dirVector = (string) $this->connection()->fetchOne('SELECT embedding::text FROM document_chunks WHERE document_id = ? LIMIT 1', [$dirDocument]);
        $retrieved = $this->connection()->fetchFirstColumn(
            'SELECT document_id FROM document_chunks WHERE department_id = ANY(CAST(? AS uuid[])) ORDER BY embedding <=> CAST(? AS vector) LIMIT 50',
            ['{'.self::COM.'}', $dirVector],
        );
        self::assertNotEmpty($retrieved);
        self::assertNotContains($dirDocument, $retrieved);
        self::assertSame(0, $this->number('SELECT count(*) FROM document_chunks c JOIN documents d ON d.id = c.document_id WHERE c.department_id <> d.department_id'));
    }

    /**
     * 50 archivos en tres niveles:
     * - 16 PDF, 12 DOCX, 9 XLSX y 7 PPTX que se importan, de ellos 4
     *   documentos, 2 hojas de cálculo y 2 presentaciones nativas de Google
     *   que se exportan;
     * - un PDF idéntico a otro (duplicado por hash);
     * - un PDF de 60 MB, una hoja nativa que exporta 11 MB, un acceso
     *   directo, una imagen y un zip, que se omiten.
     */
    private function buildFolderOf50Files(): void
    {
        $folders = [self::FOLDER, self::SUB_2026, self::SUB_2027, self::SUB_DEEP];
        $binaries = ['pdf' => 16, 'docx' => 8, 'xlsx' => 7, 'pptx' => 5];
        foreach ($binaries as $format => $count) {
            for ($i = 1; $i <= $count; ++$i) {
                $name = match ($format) {
                    'pdf' => \sprintf('Propuesta %02d.pdf', $i),
                    'docx' => \sprintf('Procedimiento %02d.docx', $i),
                    'xlsx' => \sprintf('Tarifas %02d.xlsx', $i),
                    'pptx' => \sprintf('Presentación %02d.pptx', $i),
                };
                $this->putBinary($format, \sprintf('1%s%02d', ucfirst($format), $i), $name, $folders[$i % 4]);
            }
        }
        foreach (['docx' => 4, 'xlsx' => 2, 'pptx' => 2] as $format => $count) {
            for ($i = 1; $i <= $count; ++$i) {
                $this->putNative($format, \sprintf('1Google%s%02d', ucfirst($format), $i), \sprintf('Google %s %02d', $format, $i), $this->uniqueContent($format), $folders[$i % 4]);
            }
        }

        $this->put('1PdfCopia', 'Propuesta 01 (copia).pdf', $this->contents['1Pdf01'], self::SUB_DEEP);
        $this->remote->putFile(self::SUB_2027, new RemoteFile(new RemoteId('1Grande'), new FileName('Planos completos.pdf'), 'application/pdf', 60 * 1024 * 1024, RemoteFingerprint::md5(md5('grande')), self::modified()), '%PDF-1.7 grande');
        $this->putNative('xlsx', '1HojaEnorme', 'Histórico de ventas', str_repeat('x', GoogleDriveDocumentSource::EXPORT_MAX_BYTES + 1024 * 1024), self::SUB_2026);
        $this->remote->putFile(self::FOLDER, new RemoteFile(new RemoteId('1Atajo'), new FileName('Acceso a Tarifas'), GoogleDriveDocumentSource::SHORTCUT_MIME_TYPE, null, RemoteFingerprint::revision('1'), self::modified(), isShortcut: true), '');
        $this->put('1Foto', 'Foto stand.png', 'png', mimeType: 'image/png');
        $this->put('1Zip', 'Entregables.zip', 'PK zip', self::SUB_2027, 'application/zip');

        self::assertCount(50, iterator_to_array($this->remote->listFilesRecursively($this->connectionEntity(), new RemoteId(self::FOLDER)), false));
    }

    private function putBinary(string $format, string $id, string $name, string $folder): void
    {
        $this->contents[$id] = $this->uniqueContent($format);
        $this->put($id, $name, $this->contents[$id], $folder, DocumentFormat::from($format)->mimeType());
    }

    private function putNative(string $format, string $id, string $name, string $content, string $folder): void
    {
        $this->remote->putFile($folder, new RemoteFile(
            new RemoteId($id),
            new FileName($name),
            self::NATIVE_MIME_TYPES[$format],
            null,
            RemoteFingerprint::revision('1'),
            self::modified(),
            DocumentFormat::from($format),
        ), $content);
    }

    /**
     * El fichero real del formato con un sufijo propio: finfo lo sigue
     * reconociendo y cada archivo tiene un hash distinto.
     */
    private function uniqueContent(string $format): string
    {
        $path = \dirname(__DIR__, 2).'/Fixtures/Docling/source/'.self::SOURCES[$format][0];

        return file_get_contents($path)."\n%kerno-".++$this->unique;
    }

    /**
     * Procesa con los dobles de Docling y Ollama los ProcessDocument que aún
     * no se han procesado, con la respuesta grabada del formato de cada uno.
     */
    private function processPending(): void
    {
        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);
        $messages = $this->queue()->messages;
        for (; $this->processed < \count($messages); ++$this->processed) {
            $message = $messages[$this->processed];
            $format = (string) $this->connection()->fetchOne('SELECT format FROM documents WHERE id = ?', [$message->documentId]);
            $this->extractor()->returns(DoclingFixture::extracted(self::SOURCES[$format][1]));
            $bus->dispatch($message, [new ReceivedStamp('async_ingestion')]);
        }
    }

    private function latestRunId(): string
    {
        $id = $this->connection()->fetchOne('SELECT id FROM source_sync_runs ORDER BY queued_at DESC, id DESC LIMIT 1');
        \assert(\is_string($id));

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function runCounters(string $runId): array
    {
        $row = $this->connection()->fetchAssociative('SELECT status, files_seen, files_new, files_changed, files_unchanged, files_removed, files_skipped, files_duplicate FROM source_sync_runs WHERE id = ?', [$runId]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, int>
     */
    private function trackedByStatus(): array
    {
        /** @var array<string, int> */
        return $this->connection()->fetchAllKeyValue('SELECT status, count(*)::int FROM tracked_remote_files WHERE mapping_id = ? GROUP BY status ORDER BY status', [self::MAPPING]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function driveDocuments(): array
    {
        return $this->connection()->fetchAllAssociative("SELECT * FROM documents WHERE source = 'google_drive' AND department_id = ? AND status <> 'deleted' ORDER BY original_filename", [self::COM]);
    }

    /**
     * @param list<array<string, mixed>> $documents
     *
     * @return array<string, int>
     */
    private function formats(array $documents): array
    {
        $formats = array_count_values(array_map(static fn (array $d): string => (string) $d['format'], $documents));
        ksort($formats);

        return $formats;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function fileNames(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function chunkIds(string $documentId): array
    {
        /** @var list<string> */
        return $this->connection()->fetchFirstColumn('SELECT id FROM document_chunks WHERE document_id = ? ORDER BY chunk_index', [$documentId]);
    }

    private function originalKey(string $documentId, string $format): StorageKey
    {
        return StorageKey::forOriginal(new OwningDepartmentId(self::COM), new DocumentId($documentId), DocumentFormat::from($format));
    }

    /**
     * @param list<mixed> $params
     */
    private function number(string $sql, array $params = []): int
    {
        return (int) $this->connection()->fetchOne($sql, $params);
    }

    private function switchTo(string $email): void
    {
        // El enlace de la navegación lleva el token CSRF del logout.
        $this->client->request('GET', '/documents');
        $this->client->clickLink('Cerrar sesión');
        self::assertResponseRedirects();
        $this->logInAs($email);
    }

    private function connectionEntity(): SourceConnection
    {
        $repository = self::getContainer()->get(SourceConnectionRepository::class);
        \assert($repository instanceof SourceConnectionRepository);

        return $repository->ofId(new SourceConnectionId(self::CONNECTION)) ?? throw new \LogicException('Sin conexión.');
    }

    private function queryBus(): MessengerQueryBus
    {
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);

        return new MessengerQueryBus($bus);
    }

    private function extractor(): FakeDocumentExtractor
    {
        $extractor = self::getContainer()->get(FakeDocumentExtractor::class);
        \assert($extractor instanceof FakeDocumentExtractor);

        return $extractor;
    }

    private function embedder(): FakeEmbeddingGenerator
    {
        $embedder = self::getContainer()->get(FakeEmbeddingGenerator::class);
        \assert($embedder instanceof FakeEmbeddingGenerator);

        return $embedder;
    }

    private static function modified(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-01 10:00:00 UTC');
    }
}
