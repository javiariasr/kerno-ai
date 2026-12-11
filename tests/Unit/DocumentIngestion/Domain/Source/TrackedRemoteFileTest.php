<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\ImportSkip;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFile;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackedRemoteFileTest extends TestCase
{
    use SourceFixtures;

    public function testDiscoveredImportableFileIsPending(): void
    {
        $file = self::discovered();

        self::assertSame(TrackedFileStatus::Pending, $file->status());
        self::assertTrue($file->needsImport());
        self::assertSame(self::TRACKED, $file->id()->value);
        self::assertSame(self::MAPPING, $file->mappingId()->value);
        self::assertSame(self::FILE_ID, $file->externalId()->value);
        self::assertSame('Tarifas 2027.pdf', $file->remoteName()->value);
        self::assertSame(self::PDF, $file->remoteMimeType());
        self::assertSame(2048, $file->remoteSizeBytes());
        self::assertSame('md5:a'.str_repeat('0', 31), $file->remoteFingerprint()->value);
        self::assertEquals(self::at('09:00'), $file->remoteModifiedAt());
        self::assertNull($file->documentId());
        self::assertNull($file->duplicateOf());
        self::assertNull($file->contentHash());
        self::assertNull($file->detail());
        self::assertTrue($file->wasSeenIn(new SyncRunId(self::RUN_1)));
        self::assertEquals(self::at('10:00'), $file->firstSeenAt());
        self::assertEquals(self::at('10:00'), $file->lastSeenAt());
    }

    public function testDiscoveredUnsupportedFileIsSkippedWithItsReason(): void
    {
        $file = self::discovered(self::remoteFile(name: 'foto.png', mimeType: 'image/png'));

        self::assertSame(TrackedFileStatus::SkippedUnsupported, $file->status());
        self::assertFalse($file->needsImport());
        self::assertStringContainsString('image/png', (string) $file->detail());
    }

    public function testDiscoveredTooLargeFileIsSkipped(): void
    {
        $file = self::discovered(self::remoteFile(sizeBytes: Document::MAX_SIZE_BYTES + 1));

        self::assertSame(TrackedFileStatus::SkippedTooLarge, $file->status());
    }

    public function testImportLinksTheDocument(): void
    {
        $file = self::discovered();

        $released = $file->markImported(new DocumentId(self::DOCUMENT), self::hash('v1'), self::at('10:05'));

        self::assertNull($released);
        self::assertSame(TrackedFileStatus::Tracked, $file->status());
        self::assertSame(self::DOCUMENT, $file->documentId()?->value);
        self::assertSame(hash('sha256', 'v1'), $file->contentHash()?->value);
        self::assertFalse($file->needsImport());
        self::assertEquals(self::at('10:05'), $file->updatedAt());
    }

    /**
     * Segunda sincronización sin cambios: nada que importar (criterio 3).
     */
    public function testUnchangedFileStaysTracked(): void
    {
        $file = self::tracked();

        $released = $file->observe(self::remoteFile(), new SyncRunId(self::RUN_2), self::at('11:00'));

        self::assertNull($released);
        self::assertSame(TrackedFileStatus::Tracked, $file->status());
        self::assertFalse($file->needsImport());
        self::assertTrue($file->wasSeenIn(new SyncRunId(self::RUN_2)));
        self::assertFalse($file->wasSeenIn(new SyncRunId(self::RUN_1)));
        self::assertEquals(self::at('11:00'), $file->lastSeenAt());
        self::assertEquals(self::at('10:05'), $file->updatedAt(), 'sin cambios no se toca updatedAt');
    }

    /**
     * Excel de precios modificado en origen (criterio 4, D17): vuelve a
     * pending conservando su documento hasta que la importación lo sustituya.
     */
    public function testChangedFingerprintRequeuesATrackedFile(): void
    {
        $file = self::tracked();

        $released = $file->observe(self::remoteFile(checksum: 'b', sizeBytes: 4096, modifiedAt: '10:30'), new SyncRunId(self::RUN_2), self::at('11:00'));

        self::assertNull($released);
        self::assertSame(TrackedFileStatus::Pending, $file->status());
        self::assertSame(self::DOCUMENT, $file->documentId()?->value);
        self::assertSame(4096, $file->remoteSizeBytes());
        self::assertEquals(self::at('10:30'), $file->remoteModifiedAt());
        self::assertEquals(self::at('11:00'), $file->updatedAt());
    }

    public function testAPendingFileKeepsWaitingSinceItsFirstRequeue(): void
    {
        $file = self::tracked();
        $file->observe(self::remoteFile(checksum: 'b'), new SyncRunId(self::RUN_2), self::at('11:00'));

        $file->observe(self::remoteFile(checksum: 'b'), new SyncRunId(self::RUN_1), self::at('12:00'));

        self::assertSame(TrackedFileStatus::Pending, $file->status());
        self::assertEquals(self::at('11:00'), $file->updatedAt());
        self::assertTrue($file->wasSeenIn(new SyncRunId(self::RUN_1)));
    }

    public function testRenamedFileIsRequeued(): void
    {
        $file = self::tracked();

        $file->observe(self::remoteFile(name: 'Tarifas 2027 v2.pdf'), new SyncRunId(self::RUN_2), self::at('11:00'));

        self::assertSame(TrackedFileStatus::Pending, $file->status());
        self::assertSame('Tarifas 2027 v2.pdf', $file->remoteName()->value);
    }

    public function testMetadataOnlyChangeKeepsItTracked(): void
    {
        $file = self::tracked();

        $file->observe(self::remoteFile(modifiedAt: '10:45'), new SyncRunId(self::RUN_2), self::at('11:00'));

        self::assertSame(TrackedFileStatus::Tracked, $file->status());
        self::assertEquals(self::at('10:45'), $file->remoteModifiedAt());
        self::assertEquals(self::at('11:00'), $file->updatedAt());
    }

    public function testFileThatBecomesTooLargeReleasesItsDocument(): void
    {
        $file = self::tracked();

        $released = $file->observe(self::remoteFile(checksum: 'c', sizeBytes: Document::MAX_SIZE_BYTES + 1), new SyncRunId(self::RUN_2), self::at('11:00'));

        self::assertSame(self::DOCUMENT, $released?->value);
        self::assertSame(TrackedFileStatus::SkippedTooLarge, $file->status());
        self::assertNull($file->documentId());
        self::assertNotNull($file->detail());
    }

    public function testSkippedFileStaysSkippedUntilItsContentChanges(): void
    {
        $file = self::discovered(self::remoteFile(sizeBytes: Document::MAX_SIZE_BYTES + 1));

        self::assertNull($file->observe(self::remoteFile(sizeBytes: Document::MAX_SIZE_BYTES + 1), new SyncRunId(self::RUN_2), self::at('11:00')));
        self::assertSame(TrackedFileStatus::SkippedTooLarge, $file->status());

        $file->observe(self::remoteFile(checksum: 'b', sizeBytes: 1024), new SyncRunId(self::RUN_2), self::at('12:00'));
        self::assertSame(TrackedFileStatus::Pending, $file->status());
        self::assertTrue($file->needsImport());
    }

    /**
     * Omitido al descargar (exportación de más de 10 MB): no se vuelve a
     * descargar mientras no cambie.
     */
    public function testExportTooLargeIsOnlyRetriedWhenTheFileChanges(): void
    {
        $sheet = static fn (string $revision): RemoteFile => self::remoteFile(name: 'Tarifas', mimeType: self::GOOGLE_SHEET, sizeBytes: null, checksum: $revision, exportFormat: DocumentFormat::Xlsx);
        $file = self::discovered($sheet('10'));
        $file->markSkipped(new ImportSkip(TrackedFileStatus::SkippedExportTooLarge, 'Supera el límite de exportación de 10 MB.'), self::at('10:05'));

        $file->observe($sheet('10'), new SyncRunId(self::RUN_2), self::at('11:00'));
        self::assertSame(TrackedFileStatus::SkippedExportTooLarge, $file->status());

        $file->observe($sheet('11'), new SyncRunId(self::RUN_2), self::at('12:00'));
        self::assertSame(TrackedFileStatus::Pending, $file->status());
    }

    public function testDuplicateIsReevaluatedWhenItChanges(): void
    {
        $file = self::discovered();
        $file->markDuplicate(new DocumentId(self::OTHER_DOCUMENT), self::hash('v1'), self::at('10:05'));

        self::assertSame(TrackedFileStatus::Duplicate, $file->status());
        self::assertSame(self::OTHER_DOCUMENT, $file->duplicateOf()?->value);
        self::assertNull($file->documentId());

        $file->observe(self::remoteFile(), new SyncRunId(self::RUN_2), self::at('11:00'));
        self::assertSame(TrackedFileStatus::Duplicate, $file->status());

        $file->observe(self::remoteFile(checksum: 'b'), new SyncRunId(self::RUN_2), self::at('12:00'));
        self::assertSame(TrackedFileStatus::Pending, $file->status());
        self::assertNull($file->duplicateOf());
        self::assertSame(hash('sha256', 'v1'), $file->contentHash()?->value, 'conserva el hash de la última descarga');
    }

    public function testDuplicateIsRequeuedWhenTheOriginalDisappears(): void
    {
        $file = self::discovered();
        $file->markDuplicate(new DocumentId(self::OTHER_DOCUMENT), self::hash('v1'), self::at('10:05'));

        $file->requeue(self::at('11:00'));

        self::assertSame(TrackedFileStatus::Pending, $file->status());
        self::assertNull($file->duplicateOf());
    }

    public function testOnlyDuplicatesCanBeRequeued(): void
    {
        $this->expectException(InvalidSourceTransition::class);
        self::tracked()->requeue(self::at('11:00'));
    }

    public function testTrackedFileThatBecomesADuplicateReleasesItsDocument(): void
    {
        $file = self::tracked();
        $file->observe(self::remoteFile(checksum: 'b'), new SyncRunId(self::RUN_2), self::at('11:00'));

        $released = $file->markDuplicate(new DocumentId(self::OTHER_DOCUMENT), self::hash('v2'), self::at('11:05'));

        self::assertSame(self::DOCUMENT, $released?->value);
        self::assertNull($file->documentId());
    }

    public function testFailedImportKeepsTheDocumentAndIsRetriedOnTheNextScan(): void
    {
        $file = self::tracked();
        $file->observe(self::remoteFile(checksum: 'b'), new SyncRunId(self::RUN_2), self::at('11:00'));

        $file->markImportFailed('  Drive devolvió 500 al descargar.  ', self::at('11:10'));
        self::assertSame(TrackedFileStatus::ImportFailed, $file->status());
        self::assertSame('Drive devolvió 500 al descargar.', $file->detail());
        self::assertSame(self::DOCUMENT, $file->documentId()?->value, 'el contenido anterior sigue disponible');

        $file->observe(self::remoteFile(checksum: 'b'), new SyncRunId(self::RUN_1), self::at('12:00'));
        self::assertSame(TrackedFileStatus::Pending, $file->status());
    }

    public function testFailedImportWithoutDetailGetsAGenericOne(): void
    {
        $file = self::discovered();
        $file->markImportFailed('  ', self::at('10:05'));

        self::assertNotSame('', (string) $file->detail());
    }

    /**
     * Cambio de formato: el archivo pasa a otro documento y el anterior se
     * libera.
     */
    public function testImportIntoAnotherDocumentReleasesThePreviousOne(): void
    {
        $file = self::tracked();
        $file->observe(self::remoteFile(checksum: 'b'), new SyncRunId(self::RUN_2), self::at('11:00'));

        $released = $file->markImported(new DocumentId(self::OTHER_DOCUMENT), self::hash('v2'), self::at('11:05'));

        self::assertSame(self::DOCUMENT, $released?->value);
        self::assertSame(self::OTHER_DOCUMENT, $file->documentId()?->value);
    }

    public function testReimportIntoTheSameDocumentReleasesNothing(): void
    {
        $file = self::tracked();
        $file->observe(self::remoteFile(checksum: 'b'), new SyncRunId(self::RUN_2), self::at('11:00'));

        self::assertNull($file->markImported(new DocumentId(self::DOCUMENT), self::hash('v2'), self::at('11:05')));
        self::assertSame(hash('sha256', 'v2'), $file->contentHash()?->value);
    }

    /**
     * @return iterable<string, array{\Closure(TrackedRemoteFile): mixed}>
     */
    public static function importResolutions(): iterable
    {
        yield 'importado' => [static fn (TrackedRemoteFile $f) => $f->markImported(new DocumentId(self::DOCUMENT), self::hash('x'), self::at('12:00'))];
        yield 'duplicado' => [static fn (TrackedRemoteFile $f) => $f->markDuplicate(new DocumentId(self::OTHER_DOCUMENT), self::hash('x'), self::at('12:00'))];
        yield 'omitido' => [static fn (TrackedRemoteFile $f) => $f->markSkipped(new ImportSkip(TrackedFileStatus::SkippedUnsupported, 'no'), self::at('12:00'))];
        yield 'fallido' => [static fn (TrackedRemoteFile $f) => $f->markImportFailed('error', self::at('12:00'))];
    }

    /**
     * Un mensaje de importación repetido no puede resolver un archivo que
     * ya no está pendiente.
     *
     * @param \Closure(TrackedRemoteFile): mixed $resolve
     */
    #[DataProvider('importResolutions')]
    public function testOnlyPendingFilesCanBeResolved(\Closure $resolve): void
    {
        $file = self::tracked();

        $this->expectException(InvalidSourceTransition::class);
        $resolve($file);
    }

    public function testObserveRejectsAnotherFile(): void
    {
        $this->expectException(InvalidRemoteReference::class);
        self::tracked()->observe(self::remoteFile(id: 'otroArchivo'), new SyncRunId(self::RUN_2), self::at('11:00'));
    }

    private static function discovered(?RemoteFile $file = null): TrackedRemoteFile
    {
        return TrackedRemoteFile::discover(
            new TrackedRemoteFileId(self::TRACKED),
            new FolderMappingId(self::MAPPING),
            $file ?? self::remoteFile(),
            new SyncRunId(self::RUN_1),
            self::at('10:00'),
        );
    }

    private static function tracked(): TrackedRemoteFile
    {
        $file = self::discovered();
        $file->markImported(new DocumentId(self::DOCUMENT), self::hash('v1'), self::at('10:05'));

        return $file;
    }

    private static function hash(string $content): ContentHash
    {
        return new ContentHash(hash('sha256', $content));
    }
}
