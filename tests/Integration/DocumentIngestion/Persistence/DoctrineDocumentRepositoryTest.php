<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Persistence;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentSource;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\Exception\DuplicateDocument;
use App\DocumentIngestion\Domain\Document\FailureReason;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Infrastructure\Persistence\Doctrine\DoctrineDocumentRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\OptimisticLockException;

final class DoctrineDocumentRepositoryTest extends DocumentPersistenceTestCase
{
    private const string DOC_A = '019b1000-0000-7000-8000-00000000a001';
    private const string DOC_B = '019b1000-0000-7000-8000-00000000a002';
    private const string DOC_C = '019b1000-0000-7000-8000-00000000a003';

    private DoctrineDocumentRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new DoctrineDocumentRepository($this->entityManager);
    }

    public function testRoundTripKeepsEveryField(): void
    {
        $document = self::document(self::DOC_A, self::COMMERCIAL, 'contenido');
        $document->startExtraction(self::t1());
        $document->startEmbedding(7, self::t1());
        $document->markIndexed(12, 'nomic-embed-text', self::t1());
        $this->repository->save($document);
        $this->entityManager->clear();

        $loaded = $this->repository->ofId(new DocumentId(self::DOC_A));

        self::assertNotNull($loaded);
        self::assertSame(self::COMMERCIAL, $loaded->departmentId()->value);
        self::assertSame(self::UPLOADER, $loaded->uploadedBy()->value);
        self::assertSame(DocumentSource::Upload, $loaded->source());
        self::assertSame('Tarifas.pdf', $loaded->fileName()->value);
        self::assertSame(DocumentFormat::Pdf, $loaded->format());
        self::assertSame(9, $loaded->sizeBytes());
        self::assertSame(hash('sha256', 'contenido'), $loaded->contentHash()->value);
        self::assertSame($document->storageKey()->value, $loaded->storageKey()->value);
        self::assertSame(DocumentStatus::Indexed, $loaded->status());
        self::assertSame(1, $loaded->attempts());
        self::assertSame(1, $loaded->generation());
        self::assertSame(7, $loaded->pageCount());
        self::assertSame(12, $loaded->chunkCount());
        self::assertSame('nomic-embed-text', $loaded->embeddingModel());
        self::assertEquals(self::t0(), $loaded->uploadedAt());
        self::assertEquals(self::t1(), $loaded->lastIndexedAt());
        self::assertEquals(self::t1(), $loaded->processingStartedAt());
        self::assertNull($loaded->deletedAt());
    }

    public function testFailureReasonAndDetailArePersisted(): void
    {
        $document = self::document(self::DOC_A, self::COMMERCIAL, 'contenido');
        $document->fail(FailureReason::UploaderNotAuthorized, 'El usuario ya no pertenece al departamento.', self::t1());
        $this->repository->save($document);
        $this->entityManager->clear();

        $loaded = $this->repository->ofId(new DocumentId(self::DOC_A));

        self::assertNotNull($loaded);
        self::assertSame(FailureReason::UploaderNotAuthorized, $loaded->failureReason());
        self::assertSame('El usuario ya no pertenece al departamento.', $loaded->failureDetail());
    }

    public function testVersionIncrementsOnEveryWrite(): void
    {
        $document = self::document(self::DOC_A, self::COMMERCIAL, 'contenido');
        $this->repository->save($document);
        self::assertSame(1, $this->version(self::DOC_A));

        $document->startExtraction(self::t1());
        $this->repository->save($document);
        self::assertSame(2, $this->version(self::DOC_A));
    }

    /**
     * La web y el worker escriben el mismo documento: el que llega con una
     * versión antigua no pisa el cambio del otro.
     */
    public function testConcurrentChangeIsRejectedByOptimisticLock(): void
    {
        $this->repository->save(self::document(self::DOC_A, self::COMMERCIAL, 'contenido'));
        $this->entityManager->clear();

        $document = $this->repository->ofId(new DocumentId(self::DOC_A));
        self::assertNotNull($document);
        $this->connection->executeStatement('UPDATE documents SET version = version + 1 WHERE id = ?', [self::DOC_A]);

        $document->startExtraction(self::t1());

        $this->expectException(OptimisticLockException::class);
        $this->repository->save($document);
    }

    public function testDuplicateContentInTheSameDepartmentIsRejectedWithTheExistingId(): void
    {
        $this->repository->save(self::document(self::DOC_A, self::COMMERCIAL, 'mismo contenido'));

        try {
            $this->repository->save(self::document(self::DOC_B, self::COMMERCIAL, 'mismo contenido'));
            self::fail('Se esperaba DuplicateDocument.');
        } catch (DuplicateDocument $e) {
            self::assertSame(self::DOC_A, $e->existingId->value);
        }

        // El savepoint deja la transacción utilizable tras la violación.
        self::assertSame(1, $this->fetchInt('SELECT count(*) FROM documents'));
    }

    public function testSameContentIsAllowedInAnotherDepartment(): void
    {
        $this->repository->save(self::document(self::DOC_A, self::COMMERCIAL, 'mismo contenido'));
        $this->repository->save(self::document(self::DOC_B, self::TECHNICAL, 'mismo contenido'));

        self::assertSame(2, $this->fetchInt('SELECT count(*) FROM documents'));
    }

    public function testSameContentIsAllowedAgainAfterDeletion(): void
    {
        $first = self::document(self::DOC_A, self::COMMERCIAL, 'mismo contenido');
        $this->repository->save($first);
        $first->delete(self::t1());
        $this->repository->save($first);

        $this->repository->save(self::document(self::DOC_B, self::COMMERCIAL, 'mismo contenido'));

        self::assertSame(2, $this->fetchInt('SELECT count(*) FROM documents'));
    }

    public function testActiveIdWithHashIgnoresDeletedDocumentsAndOtherDepartments(): void
    {
        $document = self::document(self::DOC_A, self::COMMERCIAL, 'contenido');
        $this->repository->save($document);
        $hash = $document->contentHash();

        self::assertSame(self::DOC_A, $this->repository->activeIdWithHash(new OwningDepartmentId(self::COMMERCIAL), $hash)?->value);
        self::assertNull($this->repository->activeIdWithHash(new OwningDepartmentId(self::TECHNICAL), $hash));

        $document->delete(self::t1());
        $this->repository->save($document);
        self::assertNull($this->repository->activeIdWithHash(new OwningDepartmentId(self::COMMERCIAL), $hash));
    }

    public function testUnknownDepartmentIsRejectedByForeignKey(): void
    {
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->repository->save(self::document(self::DOC_C, '019b1000-0000-7000-8000-0000000000ff', 'contenido'));
    }

    public function testDatabaseRejectsAnInvalidStatus(): void
    {
        $this->repository->save(self::document(self::DOC_A, self::COMMERCIAL, 'contenido'));

        $this->assertCheckViolation('chk_documents_status', fn () => $this->connection->executeStatement("UPDATE documents SET status = 'archived' WHERE id = ?", [self::DOC_A]));
    }

    public function testDatabaseRejectsAnInvalidHash(): void
    {
        $this->repository->save(self::document(self::DOC_A, self::COMMERCIAL, 'contenido'));

        $this->assertCheckViolation('chk_documents_content_hash', fn () => $this->connection->executeStatement('UPDATE documents SET content_hash_sha256 = ? WHERE id = ?', [str_repeat('G', 64), self::DOC_A]));
    }

    public function testDatabaseRequiresAFailureReasonForFailedDocuments(): void
    {
        $this->repository->save(self::document(self::DOC_A, self::COMMERCIAL, 'contenido'));

        $this->assertCheckViolation('chk_documents_failure', fn () => $this->connection->executeStatement("UPDATE documents SET status = 'failed' WHERE id = ?", [self::DOC_A]));
    }

    private function version(string $id): int
    {
        return $this->fetchInt('SELECT version FROM documents WHERE id = ?', $id);
    }
}
