<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Document;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentSource;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\Exception\InvalidDocumentSize;
use App\DocumentIngestion\Domain\Document\Exception\InvalidDocumentSource;
use App\DocumentIngestion\Domain\Document\Exception\InvalidIndexingResult;
use App\DocumentIngestion\Domain\Document\Exception\InvalidStatusTransition;
use App\DocumentIngestion\Domain\Document\FailureReason;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Document\UploaderId;
use App\DocumentIngestion\Domain\Storage\Exception\InvalidStorageKey;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentTest extends TestCase
{
    private const string DOCUMENT = '019b0f00-0000-7000-8000-0000000000a1';
    private const string DEPARTMENT = '019b0f00-0000-7000-8000-0000000000d1';
    private const string OTHER_DEPARTMENT = '019b0f00-0000-7000-8000-0000000000d2';
    private const string UPLOADER = '019b0f00-0000-7000-8000-0000000000b1';
    private const string HASH = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';

    public function testUploadStartsPendingWithItsMetadata(): void
    {
        $document = self::uploaded();

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertSame(DocumentSource::Upload, $document->source());
        self::assertNull($document->externalId());
        self::assertSame(self::DOCUMENT, $document->id()->value);
        self::assertSame(self::DEPARTMENT, $document->departmentId()->value);
        self::assertSame(self::UPLOADER, $document->uploadedBy()->value);
        self::assertSame('Tarifas 2027.pdf', $document->fileName()->value);
        self::assertSame(DocumentFormat::Pdf, $document->format());
        self::assertSame(1024, $document->sizeBytes());
        self::assertSame(self::HASH, $document->contentHash()->value);
        self::assertSame(self::DEPARTMENT.'/'.self::DOCUMENT.'/original.pdf', $document->storageKey()->value);
        self::assertSame(0, $document->attempts());
        self::assertSame(1, $document->generation());
        self::assertSame(0, $document->chunkCount());
        self::assertNull($document->pageCount());
        self::assertNull($document->failureReason());
        self::assertEquals(self::at('10:00'), $document->uploadedAt());
        self::assertEquals(self::at('10:00'), $document->updatedAt());
    }

    public function testHappyPathToIndexed(): void
    {
        $document = self::uploaded();

        $document->startExtraction(self::at('10:01'));
        self::assertSame(DocumentStatus::Extracting, $document->status());
        self::assertSame(1, $document->attempts());
        self::assertEquals(self::at('10:01'), $document->processingStartedAt());

        $document->startEmbedding(12, self::at('10:02'));
        self::assertSame(DocumentStatus::Embedding, $document->status());
        self::assertSame(12, $document->pageCount());

        $document->markIndexed(34, 'nomic-embed-text', self::at('10:03'));
        self::assertSame(DocumentStatus::Indexed, $document->status());
        self::assertSame(34, $document->chunkCount());
        self::assertSame('nomic-embed-text', $document->embeddingModel());
        self::assertEquals(self::at('10:03'), $document->lastIndexedAt());
        self::assertEquals(self::at('10:03'), $document->updatedAt());
    }

    public function testDocxHasNoPageCount(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->startEmbedding(null, self::at('10:02'));

        self::assertNull($document->pageCount());
    }

    public function testRedeliveredMessageResumesProcessing(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->startExtraction(self::at('10:05'));
        $document->startEmbedding(3, self::at('10:06'));
        $document->startEmbedding(3, self::at('10:07'));
        $document->startExtraction(self::at('10:08'));

        self::assertSame(DocumentStatus::Extracting, $document->status());
        self::assertSame(3, $document->attempts());
    }

    public function testFailureKeepsReasonAndTrimmedDetail(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->fail(FailureReason::ExtractionFailed, '  '.str_repeat('x', 1500).'  ', self::at('10:02'));

        self::assertSame(DocumentStatus::Failed, $document->status());
        self::assertSame(FailureReason::ExtractionFailed, $document->failureReason());
        self::assertSame(1000, mb_strlen((string) $document->failureDetail()));
    }

    public function testPendingDocumentCanFailBeforeExtraction(): void
    {
        $document = self::uploaded();
        $document->fail(FailureReason::UploaderNotAuthorized, '', self::at('10:01'));

        self::assertSame(FailureReason::UploaderNotAuthorized, $document->failureReason());
        self::assertNull($document->failureDetail());
        self::assertSame(0, $document->attempts());
    }

    public function testRetryAfterFailureStartsANewGeneration(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->fail(FailureReason::Timeout, 'sin respuesta', self::at('10:02'));

        $document->requestReprocess(self::at('11:00'));

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertSame(2, $document->generation());
        self::assertTrue($document->isGeneration(2));
        self::assertFalse($document->isGeneration(1));
        self::assertNull($document->failureReason());
        self::assertNull($document->failureDetail());
        self::assertSame(1, $document->attempts(), 'attempts acumula todos los procesamientos');

        $document->startExtraction(self::at('11:01'));
        self::assertSame(2, $document->attempts());
    }

    public function testReprocessOfIndexedDocumentKeepsItsChunksUntilReplaced(): void
    {
        $document = self::indexed();
        $document->requestReprocess(self::at('11:00'));

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertSame(2, $document->generation());
        self::assertSame(34, $document->chunkCount());
    }

    public function testDeleteIsFinalAndIdempotent(): void
    {
        $document = self::indexed();
        $document->delete(self::at('12:00'));
        $document->delete(self::at('13:00'));

        self::assertTrue($document->isDeleted());
        self::assertSame(0, $document->chunkCount());
        self::assertEquals(self::at('12:00'), $document->deletedAt());
        self::assertEquals(self::at('12:00'), $document->updatedAt());
    }

    public function testDocumentCanBeDeletedWhileProcessing(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->delete(self::at('10:02'));

        self::assertTrue($document->isDeleted());
    }

    /**
     * @return iterable<string, array{\Closure(Document): void, DocumentStatus, DocumentStatus}>
     */
    public static function forbiddenTransitions(): iterable
    {
        $now = self::at('12:00');

        yield 'indexar sin extraer' => [static fn (Document $d) => $d->markIndexed(1, 'm', $now), DocumentStatus::Pending, DocumentStatus::Indexed];
        yield 'vectorizar sin extraer' => [static fn (Document $d) => $d->startEmbedding(1, $now), DocumentStatus::Pending, DocumentStatus::Embedding];
        yield 'reprocesar en cola' => [static fn (Document $d) => $d->requestReprocess($now), DocumentStatus::Pending, DocumentStatus::Pending];
    }

    /**
     * @param \Closure(Document): void $action
     */
    #[DataProvider('forbiddenTransitions')]
    public function testForbiddenTransitionsFromPending(\Closure $action, DocumentStatus $from, DocumentStatus $to): void
    {
        $document = self::uploaded();

        try {
            $action($document);
            self::fail('Se esperaba InvalidStatusTransition.');
        } catch (InvalidStatusTransition $e) {
            self::assertSame($from, $e->from);
            self::assertSame($to, $e->to);
        }

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertEquals(self::at('10:00'), $document->updatedAt());
    }

    public function testIndexedDocumentCannotBeProcessedAgainWithoutReprocess(): void
    {
        $document = self::indexed();

        $this->expectException(InvalidStatusTransition::class);
        $document->startExtraction(self::at('12:00'));
    }

    public function testIndexedDocumentCannotFail(): void
    {
        $document = self::indexed();

        $this->expectException(InvalidStatusTransition::class);
        $document->fail(FailureReason::EmbeddingFailed, '', self::at('12:00'));
    }

    public function testFailedDocumentCannotBeIndexed(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->startEmbedding(1, self::at('10:02'));
        $document->fail(FailureReason::EmbeddingFailed, '', self::at('10:03'));

        $this->expectException(InvalidStatusTransition::class);
        $document->markIndexed(1, 'nomic-embed-text', self::at('10:04'));
    }

    /**
     * Un mensaje en vuelo que termina después de que el usuario borre el
     * documento no puede devolverlo a la vida.
     */
    public function testDeletedDocumentCannotChangeAnymore(): void
    {
        $now = self::at('12:00');
        $actions = [
            static fn (Document $d) => $d->startExtraction($now),
            static fn (Document $d) => $d->startEmbedding(1, $now),
            static fn (Document $d) => $d->markIndexed(1, 'm', $now),
            static fn (Document $d) => $d->fail(FailureReason::Timeout, '', $now),
            static fn (Document $d) => $d->requestReprocess($now),
        ];

        foreach ($actions as $action) {
            $document = self::uploaded();
            $document->delete(self::at('11:00'));
            try {
                $action($document);
                self::fail('Se esperaba InvalidStatusTransition.');
            } catch (InvalidStatusTransition $e) {
                self::assertSame(DocumentStatus::Deleted, $e->from);
            }
        }
    }

    public function testIndexedRequiresAtLeastOneChunk(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->startEmbedding(1, self::at('10:02'));

        $this->expectException(InvalidIndexingResult::class);
        $document->markIndexed(0, 'nomic-embed-text', self::at('10:03'));
    }

    public function testIndexedRequiresTheModel(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->startEmbedding(1, self::at('10:02'));

        $this->expectException(InvalidIndexingResult::class);
        $document->markIndexed(3, ' ', self::at('10:03'));
    }

    public function testRejectsNegativePageCount(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));

        $this->expectException(InvalidIndexingResult::class);
        $document->startEmbedding(-1, self::at('10:02'));
    }

    public function testRejectsEmptyFile(): void
    {
        $this->expectException(InvalidDocumentSize::class);
        self::uploaded(sizeBytes: 0);
    }

    public function testAcceptsExactlyTheMaximumSize(): void
    {
        self::assertSame(Document::MAX_SIZE_BYTES, self::uploaded(sizeBytes: 50 * 1024 * 1024)->sizeBytes());
    }

    public function testRejectsFilesOverFiftyMegabytes(): void
    {
        $this->expectException(InvalidDocumentSize::class);
        self::uploaded(sizeBytes: 50 * 1024 * 1024 + 1);
    }

    public function testStorageKeyMustBelongToTheDocumentAndDepartment(): void
    {
        $this->expectException(InvalidStorageKey::class);

        Document::upload(
            new DocumentId(self::DOCUMENT),
            new OwningDepartmentId(self::DEPARTMENT),
            new UploaderId(self::UPLOADER),
            new FileName('a.pdf'),
            DocumentFormat::Pdf,
            10,
            new ContentHash(self::HASH),
            StorageKey::forOriginal(new OwningDepartmentId(self::OTHER_DEPARTMENT), new DocumentId(self::DOCUMENT), DocumentFormat::Pdf),
            self::at('10:00'),
        );
    }

    public function testImportKeepsTheSourceAndExternalId(): void
    {
        $document = self::imported();

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertSame(DocumentSource::GoogleDrive, $document->source());
        self::assertSame('1AbCdEfGhIjKlMnOp', $document->externalId());
        self::assertSame(self::UPLOADER, $document->uploadedBy()->value);
        self::assertSame(1, $document->generation());
    }

    public function testImportRejectsTheUploadSource(): void
    {
        $this->expectException(InvalidDocumentSource::class);
        self::imported(source: DocumentSource::Upload);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidExternalIds(): iterable
    {
        yield 'vacío' => [''];
        yield 'solo espacios' => ['   '];
        yield 'demasiado largo' => [str_repeat('a', 256)];
    }

    #[DataProvider('invalidExternalIds')]
    public function testImportRequiresAValidExternalId(string $externalId): void
    {
        $this->expectException(InvalidDocumentSource::class);
        self::imported(externalId: $externalId);
    }

    public function testImportValidatesSizeAndStorageKey(): void
    {
        try {
            self::imported(sizeBytes: 0);
            self::fail('Se esperaba InvalidDocumentSize.');
        } catch (InvalidDocumentSize) {
        }

        $this->expectException(InvalidStorageKey::class);
        $id = new DocumentId(self::DOCUMENT);
        Document::import(
            $id,
            new OwningDepartmentId(self::DEPARTMENT),
            DocumentSource::GoogleDrive,
            'remote',
            new UploaderId(self::UPLOADER),
            new FileName('a.pdf'),
            DocumentFormat::Pdf,
            10,
            new ContentHash(self::HASH),
            StorageKey::forOriginal(new OwningDepartmentId(self::OTHER_DEPARTMENT), $id, DocumentFormat::Pdf),
            self::at('10:00'),
        );
    }

    public function testReplaceContentOfAnIndexedDocumentStartsANewGenerationKeepingItsChunks(): void
    {
        $document = self::indexed();
        $newHash = hash('sha256', 'tarifas actualizadas');

        $document->replaceContent(new ContentHash($newHash), 2048, self::at('11:00'));

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertSame(2, $document->generation());
        self::assertSame($newHash, $document->contentHash()->value);
        self::assertSame(2048, $document->sizeBytes());
        self::assertSame(34, $document->chunkCount(), 'los fragmentos anteriores siguen sirviendo');
        self::assertEquals(self::at('10:03'), $document->lastIndexedAt());
        self::assertEquals(self::at('11:00'), $document->updatedAt());
        self::assertSame(self::DEPARTMENT.'/'.self::DOCUMENT.'/original.pdf', $document->storageKey()->value);
    }

    public function testReplaceContentClearsAPreviousFailure(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->fail(FailureReason::ExtractionFailed, 'dañado', self::at('10:02'));

        $document->replaceContent(new ContentHash(hash('sha256', 'reparado')), 10, self::at('11:00'));

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertNull($document->failureReason());
        self::assertNull($document->failureDetail());
        self::assertSame(1, $document->attempts());
    }

    /**
     * Un cambio en el origen mientras el worker procesa la versión anterior:
     * la nueva generación deja obsoleto ese procesamiento.
     */
    public function testReplaceContentWhileProcessingStartsANewGeneration(): void
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->startEmbedding(3, self::at('10:02'));

        $document->replaceContent(new ContentHash(hash('sha256', 'nuevo')), 10, self::at('10:03'));

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertTrue($document->isGeneration(2));
        self::assertFalse($document->isGeneration(1));

        $document->startExtraction(self::at('10:04'));
        self::assertSame(2, $document->attempts());
    }

    public function testReplaceContentOfAPendingDocumentAlsoStartsANewGeneration(): void
    {
        $document = self::uploaded();
        $document->replaceContent(new ContentHash(hash('sha256', 'nuevo')), 10, self::at('10:01'));

        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertSame(2, $document->generation());
    }

    public function testReplaceContentValidatesTheSize(): void
    {
        $document = self::indexed();

        try {
            $document->replaceContent(new ContentHash(self::HASH), Document::MAX_SIZE_BYTES + 1, self::at('11:00'));
            self::fail('Se esperaba InvalidDocumentSize.');
        } catch (InvalidDocumentSize) {
        }

        self::assertSame(DocumentStatus::Indexed, $document->status());
        self::assertSame(1, $document->generation());
    }

    public function testRenameStartsANewGenerationBecauseTheNameIsPartOfTheChunks(): void
    {
        $document = self::indexed();

        $document->rename(new FileName('Tarifas 2027 v2.pdf'), self::at('11:00'));

        self::assertSame('Tarifas 2027 v2.pdf', $document->fileName()->value);
        self::assertSame(DocumentStatus::Pending, $document->status());
        self::assertSame(2, $document->generation());
        self::assertEquals(self::at('11:00'), $document->updatedAt());
    }

    /**
     * Contenido y nombre cambiados a la vez son un solo cambio en el origen:
     * una sola generación nueva, la que se encola.
     */
    public function testReplaceContentWithANewNameStartsASingleGeneration(): void
    {
        $document = self::indexed();

        $document->replaceContent(new ContentHash(hash('sha256', 'v2')), 2048, self::at('11:00'), new FileName('Tarifas 2027 v2.pdf'));

        self::assertSame(2, $document->generation());
        self::assertSame('Tarifas 2027 v2.pdf', $document->fileName()->value);
        self::assertSame(hash('sha256', 'v2'), $document->contentHash()->value);
    }

    public function testRenameToTheSameNameDoesNothing(): void
    {
        $document = self::indexed();

        $document->rename(new FileName('Tarifas 2027.pdf'), self::at('11:00'));

        self::assertSame(DocumentStatus::Indexed, $document->status());
        self::assertSame(1, $document->generation());
        self::assertEquals(self::at('10:03'), $document->updatedAt());
    }

    public function testDeletedDocumentCannotBeReplacedOrRenamed(): void
    {
        $actions = [
            static fn (Document $d) => $d->replaceContent(new ContentHash(hash('sha256', 'x')), 10, self::at('12:00')),
            static fn (Document $d) => $d->rename(new FileName('Otro.pdf'), self::at('12:00')),
        ];

        foreach ($actions as $action) {
            $document = self::indexed();
            $document->delete(self::at('11:00'));
            try {
                $action($document);
                self::fail('Se esperaba InvalidStatusTransition.');
            } catch (InvalidStatusTransition $e) {
                self::assertSame(DocumentStatus::Deleted, $e->from);
                self::assertSame(DocumentStatus::Pending, $e->to);
            }
            self::assertSame(1, $document->generation());
        }
    }

    private static function imported(DocumentSource $source = DocumentSource::GoogleDrive, string $externalId = '1AbCdEfGhIjKlMnOp', int $sizeBytes = 1024): Document
    {
        $id = new DocumentId(self::DOCUMENT);
        $department = new OwningDepartmentId(self::DEPARTMENT);

        return Document::import(
            $id,
            $department,
            $source,
            $externalId,
            new UploaderId(self::UPLOADER),
            new FileName('Tarifas 2027.xlsx'),
            DocumentFormat::Xlsx,
            $sizeBytes,
            new ContentHash(self::HASH),
            StorageKey::forOriginal($department, $id, DocumentFormat::Xlsx),
            self::at('10:00'),
        );
    }

    private static function uploaded(int $sizeBytes = 1024): Document
    {
        $id = new DocumentId(self::DOCUMENT);
        $department = new OwningDepartmentId(self::DEPARTMENT);

        return Document::upload(
            $id,
            $department,
            new UploaderId(self::UPLOADER),
            new FileName('Tarifas 2027.pdf'),
            DocumentFormat::Pdf,
            $sizeBytes,
            new ContentHash(self::HASH),
            StorageKey::forOriginal($department, $id, DocumentFormat::Pdf),
            self::at('10:00'),
        );
    }

    private static function indexed(): Document
    {
        $document = self::uploaded();
        $document->startExtraction(self::at('10:01'));
        $document->startEmbedding(12, self::at('10:02'));
        $document->markIndexed(34, 'nomic-embed-text', self::at('10:03'));

        return $document;
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-11 '.$time.':00+00:00');
    }
}
