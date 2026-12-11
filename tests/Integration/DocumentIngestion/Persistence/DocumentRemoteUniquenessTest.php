<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Persistence;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentSource;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Document\UploaderId;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\DocumentIngestion\Infrastructure\Persistence\Doctrine\DoctrineDocumentRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Índice uniq_documents_department_source_external (D20): un documento vivo
 * por departamento, origen y archivo remoto.
 */
final class DocumentRemoteUniquenessTest extends DocumentPersistenceTestCase
{
    private const string DOC_A = '019b1000-0000-7000-8000-00000000a001';
    private const string DOC_B = '019b1000-0000-7000-8000-00000000a002';
    private const string DRIVE_FILE = '1AbCdEfGhIjKlMnOp';

    private DoctrineDocumentRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new DoctrineDocumentRepository($this->entityManager);
    }

    public function testImportedDocumentKeepsItsSourceAndExternalId(): void
    {
        $this->repository->save(self::imported(self::DOC_A, self::COMMERCIAL, 'v1'));
        $this->entityManager->clear();

        $loaded = $this->repository->ofId(new DocumentId(self::DOC_A));

        self::assertNotNull($loaded);
        self::assertSame(DocumentSource::GoogleDrive, $loaded->source());
        self::assertSame(self::DRIVE_FILE, $loaded->externalId());
    }

    public function testReplacedContentAndNameArePersisted(): void
    {
        $this->repository->save(self::imported(self::DOC_A, self::COMMERCIAL, 'v1'));
        $this->entityManager->clear();
        $document = $this->repository->ofId(new DocumentId(self::DOC_A));
        \assert(null !== $document);

        $document->replaceContent(new ContentHash(hash('sha256', 'v2')), 4096, self::t1());
        $document->rename(new FileName('Tarifas 2027 v2.xlsx'), self::t1());
        $this->repository->save($document);
        $this->entityManager->clear();

        $loaded = $this->repository->ofId(new DocumentId(self::DOC_A));
        self::assertNotNull($loaded);
        self::assertSame(hash('sha256', 'v2'), $loaded->contentHash()->value);
        self::assertSame(4096, $loaded->sizeBytes());
        self::assertSame('Tarifas 2027 v2.xlsx', $loaded->fileName()->value);
        self::assertSame(3, $loaded->generation());
    }

    public function testSameRemoteFileTwiceInTheSameDepartmentIsRejected(): void
    {
        $this->repository->save(self::imported(self::DOC_A, self::COMMERCIAL, 'v1'));

        try {
            $this->repository->save(self::imported(self::DOC_B, self::COMMERCIAL, 'otro contenido'));
            self::fail('Se esperaba la violación del índice.');
        } catch (UniqueConstraintViolationException $e) {
            self::assertStringContainsString('uniq_documents_department_source_external', $e->getMessage());
        }
    }

    /**
     * Una subcarpeta vinculada a otro departamento tiene su propia copia.
     */
    public function testSameRemoteFileIsAllowedInAnotherDepartment(): void
    {
        $this->repository->save(self::imported(self::DOC_A, self::COMMERCIAL, 'v1'));
        $this->repository->save(self::imported(self::DOC_B, self::TECHNICAL, 'v1'));

        self::assertSame(2, $this->fetchInt('SELECT count(*) FROM documents WHERE external_id = ?', self::DRIVE_FILE));
    }

    /**
     * Borrado en origen y restaurado: se vuelve a importar.
     */
    public function testRemoteFileCanBeImportedAgainAfterDeletion(): void
    {
        $first = self::imported(self::DOC_A, self::COMMERCIAL, 'v1');
        $first->delete(self::t1());
        $this->repository->save($first);

        $this->repository->save(self::imported(self::DOC_B, self::COMMERCIAL, 'v1'));

        self::assertSame(1, $this->fetchInt("SELECT count(*) FROM documents WHERE external_id = ? AND status <> 'deleted'", self::DRIVE_FILE));
    }

    public function testUploadsAreNotAffected(): void
    {
        $this->insertDocument(self::document(self::DOC_A, self::COMMERCIAL, 'uno'));
        $this->insertDocument(self::document(self::DOC_B, self::COMMERCIAL, 'dos'));

        self::assertSame(2, $this->fetchInt("SELECT count(*) FROM documents WHERE source = 'upload'"));
    }

    private static function imported(string $id, string $departmentId, string $content): Document
    {
        $documentId = new DocumentId($id);
        $department = new OwningDepartmentId($departmentId);

        return Document::import(
            $documentId,
            $department,
            DocumentSource::GoogleDrive,
            self::DRIVE_FILE,
            new UploaderId(self::UPLOADER),
            new FileName('Tarifas 2027.xlsx'),
            DocumentFormat::Xlsx,
            \strlen($content),
            new ContentHash(hash('sha256', $content)),
            StorageKey::forOriginal($department, $documentId, DocumentFormat::Xlsx),
            self::t0(),
        );
    }
}
