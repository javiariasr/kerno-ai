<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application;

use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Command\UploadDocument;
use App\DocumentIngestion\Application\Event\DocumentUploaded;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\Exception\DuplicateDocument;
use App\DocumentIngestion\Domain\Document\Exception\InvalidDocumentSize;
use App\DocumentIngestion\Domain\Document\Exception\UnsupportedDocumentFormat;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;

final class UploadDocumentTest extends DocumentApplicationTestCase
{
    public function testManagerUploadsToTheirDepartment(): void
    {
        $this->upload('%PDF-1.7 propuesta comercial');

        $view = $this->view();
        self::assertSame(DocumentStatus::Pending, $view->status);
        self::assertSame('Propuesta 2027.pdf', $view->fileName);
        self::assertSame('pdf', $view->format);
        self::assertSame(\strlen('%PDF-1.7 propuesta comercial'), $view->sizeBytes);
        self::assertSame(self::COMMERCIAL, $view->departmentId);
        self::assertSame(self::COMMERCIAL_MANAGER, $view->uploadedBy);

        $key = self::originalKey();
        self::assertTrue($this->storage->exists($key));
        $handle = $this->storage->open($key);
        self::assertSame('%PDF-1.7 propuesta comercial', stream_get_contents($handle));

        self::assertEquals([new ProcessDocument(self::DOCUMENT, self::COMMERCIAL_MANAGER, 1)], $this->queue->messages);

        $event = $this->events->single(DocumentUploaded::class);
        self::assertSame(self::DOCUMENT, $event->documentId);
        self::assertSame(self::COMMERCIAL, $event->departmentId);
        self::assertSame('jefa.comercial@empresa.es', $event->actor->email);
        self::assertSame([self::COMMERCIAL], $event->actor->departmentIds);
        self::assertSame(hash('sha256', '%PDF-1.7 propuesta comercial'), $event->contentHash);
        self::assertSame('pdf', $event->format);
        self::assertEquals(self::now(), $event->occurredAt);
    }

    public function testEmployeeCannotUpload(): void
    {
        $this->expectException(AccessDenied::class);

        $this->upload(actorId: self::COMMERCIAL_EMPLOYEE);
    }

    public function testManagerCannotUploadToAnotherDepartment(): void
    {
        try {
            $this->upload(actorId: self::TECHNICAL_MANAGER, departmentId: self::COMMERCIAL);
            self::fail('Se esperaba AccessDenied.');
        } catch (AccessDenied) {
        }

        self::assertSame([], $this->queue->messages);
        self::assertFalse($this->storage->exists(self::originalKey()));
    }

    public function testSameContentInTheSameDepartmentIsADuplicate(): void
    {
        $this->upload('contenido repetido');

        try {
            $this->upload('contenido repetido', documentId: '019b2000-0000-7000-8000-0000000000f2', fileName: 'Copia.pdf');
            self::fail('Se esperaba DuplicateDocument.');
        } catch (DuplicateDocument $e) {
            self::assertSame(self::DOCUMENT, $e->existingId->value);
        }

        self::assertCount(1, $this->queue->messages);
        self::assertFalse($this->storage->exists(self::originalKey('019b2000-0000-7000-8000-0000000000f2')));
    }

    public function testSameContentInAnotherDepartmentIsAllowed(): void
    {
        $this->upload('contenido compartido');
        $this->upload('contenido compartido', actorId: self::TECHNICAL_MANAGER, departmentId: self::TECHNICAL, documentId: '019b2000-0000-7000-8000-0000000000f2');

        self::assertCount(2, $this->queue->messages);
    }

    public function testUnsupportedFormatIsRejected(): void
    {
        $this->expectException(UnsupportedDocumentFormat::class);

        $this->upload(mimeType: 'text/plain');
    }

    public function testFileOverTheMaximumSizeIsRejectedBeforeHashing(): void
    {
        $path = $this->uploadedFile('');
        // Archivo disperso: ocupa 50 MB + 1 sin escribirlos.
        $handle = fopen($path, 'r+');
        \assert(\is_resource($handle));
        ftruncate($handle, Document::MAX_SIZE_BYTES + 1);
        fclose($handle);

        $this->expectException(InvalidDocumentSize::class);

        $this->dispatch(new UploadDocument(
            $this->contextOf(self::COMMERCIAL_MANAGER),
            self::DOCUMENT,
            self::COMMERCIAL,
            $path,
            'Enorme.pdf',
            'application/pdf',
        ));
    }

    public function testEmptyFileIsRejected(): void
    {
        $this->expectException(InvalidDocumentSize::class);

        $this->upload('');
    }
}
