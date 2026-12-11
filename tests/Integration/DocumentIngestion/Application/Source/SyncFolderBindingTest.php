<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Event\DocumentUploaded;
use App\DocumentIngestion\Application\Event\RemoteDocumentContentReplaced;
use App\DocumentIngestion\Application\Event\RemoteDocumentRemoved;
use App\DocumentIngestion\Application\Event\SourceSyncCompleted;
use App\DocumentIngestion\Application\Event\SourceSyncFailed;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileTooLarge;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Storage\StorageKey;

/**
 * Escaneo e importación (D16-D23): primera pasada, pasadas sin cambios,
 * cambios de huella, contenido y nombre, duplicados, omisiones, borrados en
 * origen y listados interrumpidos.
 */
final class SyncFolderBindingTest extends SourceApplicationTestCase
{
    public function testTheFirstSyncImportsEveryImportableFileInEveryLevel(): void
    {
        $this->put('1Oferta', 'Oferta Acme.pdf', self::pdf('oferta acme'));
        $this->put('1Tarifas', 'Tarifas 2027.pdf', self::pdf('tarifas'), self::FOLDER.'/2027');
        $this->put('1Notas', 'notas.txt', 'notas internas', mimeType: 'text/plain');
        $this->put('1Video', 'Presentación.pdf', self::pdf('enorme'), sizeBytes: Document::MAX_SIZE_BYTES + 1);

        $runId = $this->sync();

        $run = $this->syncRun($runId);
        self::assertSame('succeeded', $run['status']);
        self::assertSame([4, 4, 0, 0, 0, 2, 0], [$run['files_seen'], $run['files_new'], $run['files_changed'], $run['files_unchanged'], $run['files_removed'], $run['files_skipped'], $run['files_duplicate']]);

        self::assertSame('tracked', $this->trackedStatus('1Oferta'));
        self::assertSame('tracked', $this->trackedStatus('1Tarifas'));
        self::assertSame('skipped_unsupported', $this->trackedStatus('1Notas'));
        self::assertSame('skipped_too_large', $this->trackedStatus('1Video'));
        self::assertSame(['1Oferta', '1Tarifas'], $this->remote->downloads, 'lo omitido por sus metadatos no se descarga');

        $document = $this->documentOf('1Oferta');
        self::assertNotNull($document);
        self::assertSame('google_drive', $document['source']);
        self::assertSame(self::COMMERCIAL, $document['department_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $document['uploaded_by'], 'en nombre del propietario (D13)');
        self::assertSame('Oferta Acme.pdf', $document['original_filename']);
        self::assertSame('pending', $document['status']);
        self::assertSame($document['id'], $this->tracked('1Oferta')['document_id'] ?? null);
        self::assertTrue($this->storage->exists(self::originalKey((string) $document['id'])));

        self::assertCount(2, $this->queue->messages, 'cada documento nuevo se procesa');
        self::assertCount(2, $this->events->ofType(DocumentUploaded::class));
        $completed = $this->events->ofType(SourceSyncCompleted::class);
        self::assertCount(1, $completed);
        self::assertSame('cli', $completed[0]->trigger);
        self::assertSame(self::COMMERCIAL_MANAGER, $completed[0]->actor->userId);
        self::assertNotNull($this->mapping()['last_synced_at']);
    }

    public function testASecondSyncWithoutChangesDownloadsNothing(): void
    {
        $this->put('1Oferta', 'Oferta Acme.pdf', self::pdf('oferta acme'));
        $this->put('1Notas', 'notas.txt', 'notas', mimeType: 'text/plain');
        $this->sync();
        $downloads = $this->remote->downloads;
        $imports = \count($this->syncQueue->imports);

        $runId = $this->sync();

        self::assertSame($downloads, $this->remote->downloads);
        self::assertCount($imports, $this->syncQueue->imports);
        self::assertCount(1, $this->queue->messages);
        $run = $this->syncRun($runId);
        self::assertSame([2, 0, 0, 2, 0], [$run['files_seen'], $run['files_new'], $run['files_changed'], $run['files_unchanged'], $run['files_removed']]);
    }

    public function testAChangedFingerprintWithTheSameBytesOnlyUpdatesTheFingerprint(): void
    {
        $this->put('1Oferta', 'Oferta Acme.pdf', self::pdf('oferta acme'));
        $this->sync();
        $before = $this->documentOf('1Oferta');

        $this->put('1Oferta', 'Oferta Acme.pdf', self::pdf('oferta acme'), revision: '8');
        $runId = $this->sync();

        self::assertSame(['1Oferta', '1Oferta'], $this->remote->downloads, 'se descarga para confirmar con SHA-256');
        self::assertSame(1, $this->syncRun($runId)['files_changed']);
        self::assertSame($before, $this->documentOf('1Oferta'), 'el documento no cambia');
        self::assertCount(1, $this->queue->messages, 'no se vuelve a procesar');
        self::assertSame('tracked', $this->trackedStatus('1Oferta'));
        self::assertSame('revision:8', $this->tracked('1Oferta')['remote_fingerprint'] ?? null);
        self::assertSame([], $this->events->ofType(RemoteDocumentContentReplaced::class));
    }

    /**
     * Criterio 4 (D17): el Excel de precios cambia en Drive y el documento
     * pasa a una nueva generación con el contenido nuevo.
     */
    public function testAModifiedFileReplacesTheContentOfTheSameDocument(): void
    {
        $this->put('1Tarifas', 'Tarifas 2027.pdf', self::pdf('precio 100'));
        $this->sync();
        $documentId = $this->documentIdOf('1Tarifas');

        $this->put('1Tarifas', 'Tarifas 2027.pdf', self::pdf('precio 120'));
        $this->sync();

        $document = $this->documentOf('1Tarifas');
        self::assertNotNull($document);
        self::assertSame($documentId, $document['id'], 'mismo documento');
        self::assertSame(2, $document['generation']);
        self::assertSame(hash('sha256', self::pdf('precio 120')), $document['content_hash_sha256']);
        self::assertSame('pending', $document['status']);
        $stream = $this->storage->open(self::originalKey($documentId));
        self::assertSame(self::pdf('precio 120'), stream_get_contents($stream));
        fclose($stream);

        $last = $this->queue->last();
        self::assertEquals(new ProcessDocument($documentId, self::COMMERCIAL_MANAGER, 2), $last);
        $replaced = $this->events->ofType(RemoteDocumentContentReplaced::class);
        self::assertCount(1, $replaced);
        self::assertSame(hash('sha256', self::pdf('precio 100')), $replaced[0]->previousContentHash);
        self::assertNull($replaced[0]->previousFileName);
        self::assertSame(1, $this->countRows("SELECT count(*) FROM documents WHERE external_id = '1Tarifas'"));
    }

    public function testARenamedFileIsReprocessedWithItsNewName(): void
    {
        $this->put('1Tarifas', 'Tarifas 2027.pdf', self::pdf('precio 100'));
        $this->sync();
        $documentId = $this->documentIdOf('1Tarifas');

        $this->put('1Tarifas', 'Tarifas 2027 definitivas.pdf', self::pdf('precio 100'));
        $this->sync();

        $document = $this->documentOf('1Tarifas');
        self::assertNotNull($document);
        self::assertSame($documentId, $document['id']);
        self::assertSame('Tarifas 2027 definitivas.pdf', $document['original_filename']);
        self::assertSame(2, $document['generation']);
        self::assertEquals(new ProcessDocument($documentId, self::COMMERCIAL_MANAGER, 2), $this->queue->last());
        $replaced = $this->events->ofType(RemoteDocumentContentReplaced::class);
        self::assertSame('Tarifas 2027.pdf', $replaced[0]->previousFileName ?? null);
    }

    public function testAFileRenamedAndModifiedTogetherStartsASingleGeneration(): void
    {
        $this->put('1Tarifas', 'Tarifas 2027.pdf', self::pdf('precio 100'));
        $this->sync();
        $documentId = $this->documentIdOf('1Tarifas');

        $this->put('1Tarifas', 'Tarifas 2027 v2.pdf', self::pdf('precio 120'));
        $this->sync();

        $document = $this->documentOf('1Tarifas');
        self::assertNotNull($document);
        self::assertSame('Tarifas 2027 v2.pdf', $document['original_filename']);
        self::assertSame(2, $document['generation'], 'sin saltarse la generación 2');
        self::assertEquals(new ProcessDocument($documentId, self::COMMERCIAL_MANAGER, 2), $this->queue->last());
        $replaced = $this->events->ofType(RemoteDocumentContentReplaced::class);
        self::assertCount(1, $replaced);
        self::assertSame(2, $replaced[0]->generation);
        self::assertSame('Tarifas 2027.pdf', $replaced[0]->previousFileName);
    }

    public function testADuplicateIsImportedOnceTheOriginalIsDeletedAtSource(): void
    {
        $this->put('1Original', 'Oferta.pdf', self::pdf('misma oferta'));
        $this->put('1Copia', 'Oferta (copia).pdf', self::pdf('misma oferta'));
        $this->sync();

        $originalId = $this->documentIdOf('1Original');
        self::assertSame('duplicate', $this->trackedStatus('1Copia'));
        self::assertSame($originalId, $this->tracked('1Copia')['duplicate_of'] ?? null);
        self::assertNull($this->documentOf('1Copia'));

        $this->remote->removeFile('1Original');
        $runId = $this->sync();

        self::assertNull($this->documentOf('1Original'));
        self::assertNull($this->tracked('1Original'));
        self::assertSame('tracked', $this->trackedStatus('1Copia'));
        $copy = $this->documentOf('1Copia');
        self::assertNotNull($copy);
        self::assertSame('Oferta (copia).pdf', $copy['original_filename']);
        self::assertSame(1, $this->syncRun($runId)['files_removed']);
    }

    public function testADuplicateOfAManualUploadIsNotImported(): void
    {
        $this->upload(self::pdf('subida a mano'));
        $this->put('1Igual', 'Igual.pdf', self::pdf('subida a mano'));

        $this->sync();

        self::assertSame('duplicate', $this->trackedStatus('1Igual'));
        self::assertSame(self::DOCUMENT, $this->tracked('1Igual')['duplicate_of'] ?? null);
    }

    public function testAFileAboveTheSizeLimitIsSkippedWithoutDownloadingIt(): void
    {
        $this->put('1Grande', 'Planos.pdf', self::pdf('planos'), sizeBytes: 60 * 1024 * 1024);

        $this->sync();

        self::assertSame('skipped_too_large', $this->trackedStatus('1Grande'));
        self::assertSame([], $this->remote->downloads);
        self::assertStringContainsString('máximo', (string) ($this->tracked('1Grande')['detail'] ?? ''));
    }

    public function testADownloadThatExceedsTheLimitIsSkipped(): void
    {
        $this->put('1Mentira', 'Declara poco.pdf', self::pdf('declara poco'));
        $this->remote->failDownload('1Mentira', RemoteFileTooLarge::download(new RemoteId('1Mentira'), Document::MAX_SIZE_BYTES));

        $this->sync();

        self::assertSame('skipped_too_large', $this->trackedStatus('1Mentira'));
        self::assertNull($this->documentOf('1Mentira'));
    }

    public function testAnExportAboveTenMegabytesIsSkipped(): void
    {
        $this->put('1DocEnorme', 'Manual', 'x', mimeType: 'application/vnd.google-apps.document', revision: '3', exportFormat: DocumentFormat::Docx);
        $this->remote->failDownload('1DocEnorme', RemoteFileTooLarge::export(new RemoteId('1DocEnorme'), 'supera 10 MB'));

        $this->sync();

        self::assertSame('skipped_export_too_large', $this->trackedStatus('1DocEnorme'));
        self::assertNull($this->documentOf('1DocEnorme'));
    }

    public function testAGoogleDocIsExportedAndImportedAsDocx(): void
    {
        $docx = file_get_contents(__DIR__.'/../../../../Fixtures/Docling/source/procedimiento.docx');
        self::assertIsString($docx);
        $this->put('1GoogleDoc', 'Procedimiento de montaje', $docx, mimeType: 'application/vnd.google-apps.document', revision: '12', exportFormat: DocumentFormat::Docx);

        $this->sync();

        $document = $this->documentOf('1GoogleDoc');
        self::assertNotNull($document);
        self::assertSame('docx', $document['format']);
        self::assertSame('Procedimiento de montaje.docx', $document['original_filename'], 'el nombre lleva la extensión del formato exportado');
        self::assertSame('Procedimiento de montaje', $this->tracked('1GoogleDoc')['remote_name'] ?? null);
    }

    public function testContentInAnUnsupportedFormatIsSkippedAfterDownloadingIt(): void
    {
        $this->put('1Falso', 'Disfrazado.pdf', 'esto es texto plano');

        $this->sync();

        self::assertSame('skipped_unsupported', $this->trackedStatus('1Falso'));
        self::assertStringContainsString('text/plain', (string) ($this->tracked('1Falso')['detail'] ?? ''));
        self::assertNull($this->documentOf('1Falso'));
    }

    public function testAFileDeletedAtSourceRemovesItsDocumentChunksAndFiles(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->put('1Otra', 'Otra.pdf', self::pdf('otra'));
        $this->sync();
        $documentId = $this->documentIdOf('1Oferta');
        foreach ($this->queue->messages as $message) {
            $this->process($message);
        }
        self::assertGreaterThan(0, $this->chunkCount($documentId));
        $this->events->clear();

        $this->remote->removeFile('1Oferta');
        $runId = $this->sync();

        self::assertSame('deleted', $this->connection->fetchOne('SELECT status FROM documents WHERE id = ?', [$documentId]));
        self::assertSame(0, $this->chunkCount($documentId));
        self::assertFalse($this->storage->exists(self::originalKey($documentId)));
        self::assertNull($this->tracked('1Oferta'));
        self::assertNotNull($this->documentOf('1Otra'));
        self::assertSame(1, $this->syncRun($runId)['files_removed']);

        $removed = $this->events->ofType(RemoteDocumentRemoved::class);
        self::assertCount(1, $removed);
        self::assertSame(RemoteDocumentRemoved::DELETED_AT_SOURCE, $removed[0]->reason);
        self::assertSame($documentId, $removed[0]->documentId);
        self::assertSame('cli', $removed[0]->trigger);
    }

    /**
     * D19: con el listado interrumpido no se borra nada, aunque falten
     * archivos en lo que llegó a listarse.
     */
    public function testANetworkCutWhileListingDeletesNothing(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->put('1Tarifas', 'Tarifas.pdf', self::pdf('tarifas'));
        $this->sync();
        $this->events->clear();

        $this->remote->failListing(RemoteSourceUnavailable::because('Connection reset by peer'), after: 1);
        $runId = $this->sync();

        $run = $this->syncRun($runId);
        self::assertSame('failed', $run['status']);
        self::assertStringContainsString('Connection reset by peer', (string) $run['error']);
        self::assertNotNull($this->documentOf('1Oferta'));
        self::assertNotNull($this->documentOf('1Tarifas'));
        self::assertNotNull($this->tracked('1Oferta'));
        self::assertNotNull($this->tracked('1Tarifas'));
        self::assertSame([], $this->events->ofType(RemoteDocumentRemoved::class));
        self::assertCount(1, $this->events->ofType(SourceSyncFailed::class));
        self::assertSame('failed', $this->mapping()['last_sync_status']);
    }

    public function testAMissingFileIsRemovedOnlyByACompleteListing(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->put('1Tarifas', 'Tarifas.pdf', self::pdf('tarifas'));
        $this->sync();
        $this->remote->removeFile('1Oferta');

        $this->remote->failListing(RemoteSourceUnavailable::because('HTTP 503'), after: 1);
        $this->sync();
        self::assertNotNull($this->documentOf('1Oferta'), 'el listado parcial no lo borra');

        $this->remote->failListing(null);
        $this->sync();
        self::assertNull($this->documentOf('1Oferta'));
        self::assertNotNull($this->documentOf('1Tarifas'));
    }

    public function testAFailedImportIsRetriedOnTheNextSync(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->remote->failDownload('1Oferta', RemoteAccessDenied::because('Sin permiso'));
        $this->sync();
        self::assertSame('import_failed', $this->trackedStatus('1Oferta'));

        $this->remote->failDownload('1Oferta', null);
        $this->sync();

        self::assertSame('tracked', $this->trackedStatus('1Oferta'));
        self::assertNotNull($this->documentOf('1Oferta'));
    }

    public function testATransientDownloadErrorIsRethrownForMessengerToRetry(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->remote->failDownload('1Oferta', RemoteSourceUnavailable::because('HTTP 503'));
        $this->requestSync();
        $this->runPendingSyncs();

        try {
            $this->runPendingImports();
            self::fail('Se esperaba RemoteSourceUnavailable.');
        } catch (RemoteSourceUnavailable) {
        }
        self::assertSame('pending', $this->trackedStatus('1Oferta'));
    }

    public function testARepeatedImportMessageDoesNothing(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->sync();

        $this->handle($this->syncQueue->imports[0], 'async_source_import');

        self::assertSame(['1Oferta'], $this->remote->downloads);
        self::assertSame(1, $this->countRows("SELECT count(*) FROM documents WHERE external_id = '1Oferta'"));
    }

    public function testDocumentsStayInTheDepartmentOfTheMapping(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->sync();

        $documentId = $this->documentIdOf('1Oferta');
        self::assertTrue($this->storage->exists(StorageKey::forOriginal(new OwningDepartmentId(self::COMMERCIAL), new DocumentId($documentId), DocumentFormat::Pdf)));
        self::assertSame(0, $this->countRows('SELECT count(*) FROM documents WHERE department_id = ?', self::TECHNICAL));
    }
}
