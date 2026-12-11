<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application;

use App\DocumentIngestion\Application\Command\DocumentRegistrar;
use App\DocumentIngestion\Application\Command\NewDocumentFile;
use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Event\DocumentUploaded;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Document\DocumentSource;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\Exception\DuplicateDocument;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;

/**
 * Registro de documentos importados de un origen remoto. La subida manual,
 * que usa el mismo servicio, la cubre UploadDocumentTest.
 */
final class DocumentRegistrarTest extends DocumentApplicationTestCase
{
    private const string DRIVE_FILE = '1AbCdEfGhIjKlMnOpQrStUv';
    private const string XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private DocumentRegistrar $registrar;
    private DocumentRepository $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $registrar = self::getContainer()->get(DocumentRegistrar::class);
        $documents = self::getContainer()->get(DocumentRepository::class);
        \assert($registrar instanceof DocumentRegistrar && $documents instanceof DocumentRepository);
        $this->registrar = $registrar;
        $this->documents = $documents;
    }

    public function testImportedFileIsRegisteredWithItsSourceAndQueued(): void
    {
        $document = $this->import('tarifas xlsx');

        self::assertSame(DocumentSource::GoogleDrive, $document->source());
        self::assertSame(self::DRIVE_FILE, $document->externalId());

        $this->entityManager->clear();
        $stored = $this->documents->ofId(new DocumentId(self::DOCUMENT));
        self::assertNotNull($stored);
        self::assertSame(DocumentSource::GoogleDrive, $stored->source());
        self::assertSame(self::DRIVE_FILE, $stored->externalId());
        self::assertSame(DocumentStatus::Pending, $stored->status());
        self::assertSame(self::COMMERCIAL_MANAGER, $stored->uploadedBy()->value, 'el propietario de la vinculación (D13)');

        self::assertTrue($this->storage->exists($stored->storageKey()));
        self::assertEquals([new ProcessDocument(self::DOCUMENT, self::COMMERCIAL_MANAGER, 1)], $this->queue->messages);

        $event = $this->events->single(DocumentUploaded::class);
        self::assertSame('google_drive', $event->source);
        self::assertSame('xlsx', $event->format);
    }

    public function testOwnerMustStillManageTheDepartment(): void
    {
        try {
            $this->import(actorId: self::COMMERCIAL_EMPLOYEE);
            self::fail('Se esperaba AccessDenied.');
        } catch (AccessDenied) {
        }

        self::assertSame([], $this->queue->messages);
    }

    public function testImportedContentEqualToAnUploadIsADuplicate(): void
    {
        $this->upload('mismo contenido');

        try {
            $this->import('mismo contenido', documentId: '019b2000-0000-7000-8000-0000000000f2');
            self::fail('Se esperaba DuplicateDocument.');
        } catch (DuplicateDocument $e) {
            self::assertSame(self::DOCUMENT, $e->existingId->value);
        }

        self::assertCount(1, $this->queue->messages);
    }

    private function import(string $content = 'tarifas xlsx', string $actorId = self::COMMERCIAL_MANAGER, string $documentId = self::DOCUMENT): Document
    {
        return $this->registrar->register(new NewDocumentFile(
            $this->contextOf($actorId),
            $documentId,
            self::COMMERCIAL,
            $this->uploadedFile($content),
            'Tarifas 2027',
            self::XLSX,
            DocumentSource::GoogleDrive,
            self::DRIVE_FILE,
        ));
    }
}
