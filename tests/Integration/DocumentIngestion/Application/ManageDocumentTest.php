<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application;

use App\DocumentIngestion\Application\Command\DeleteDocument;
use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Command\ReprocessDocument;
use App\DocumentIngestion\Application\Event\DocumentDeleted;
use App\DocumentIngestion\Application\Event\DocumentReprocessRequested;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\Exception\DocumentNotFound;
use App\DocumentIngestion\Domain\Document\Exception\InvalidStatusTransition;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;

/**
 * Reprocesar y borrar: ROLE_MANAGER del departamento del documento (D10).
 */
final class ManageDocumentTest extends DocumentApplicationTestCase
{
    public function testDeleteRemovesChunksAndFilesAndKeepsTheRecord(): void
    {
        $this->uploadAndIndex();
        self::assertSame(2, $this->chunkCount());

        $this->dispatch(new DeleteDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));

        self::assertSame(0, $this->chunkCount());
        self::assertFalse($this->storage->exists(self::originalKey()));
        self::assertNull($this->storage->getArtifact(self::extractionKey()));
        self::assertSame(
            'deleted',
            $this->connection->fetchOne('SELECT status FROM documents WHERE id = ?', [self::DOCUMENT]),
        );

        $event = $this->events->single(DocumentDeleted::class);
        self::assertSame(self::DOCUMENT, $event->documentId);
        self::assertSame('indexed', $event->previousStatus);
        self::assertSame(2, $event->deletedChunkCount);
        self::assertSame('Propuesta 2027.pdf', $event->fileName);

        try {
            $this->view();
            self::fail('Un documento borrado no se muestra.');
        } catch (DocumentNotFound) {
        }
    }

    public function testDeletingTwiceIsHarmless(): void
    {
        $this->uploadAndIndex();
        $actor = $this->contextOf(self::COMMERCIAL_MANAGER);

        $this->dispatch(new DeleteDocument($actor, self::DOCUMENT));
        $this->dispatch(new DeleteDocument($actor, self::DOCUMENT));

        self::assertCount(1, $this->events->ofType(DocumentDeleted::class));
    }

    public function testMessageForADeletedDocumentDoesNothing(): void
    {
        $this->upload();
        $this->dispatch(new DeleteDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));

        $this->process(new ProcessDocument(self::DOCUMENT, self::COMMERCIAL_MANAGER, 1));

        self::assertSame(0, $this->extractor->calls);
        self::assertSame(0, $this->chunkCount());
    }

    public function testSameContentCanBeUploadedAgainAfterDeleting(): void
    {
        $this->upload('contenido');
        $this->dispatch(new DeleteDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));

        $this->upload('contenido', documentId: '019b2000-0000-7000-8000-0000000000f2');

        self::assertCount(2, $this->queue->messages);
    }

    public function testReprocessAFailedDocument(): void
    {
        $this->upload();
        $this->extractor->failWith(ExtractionFailed::rejected('archivo dañado'));
        $this->process($this->queue->last());
        self::assertSame(DocumentStatus::Failed, $this->view()->status);

        $this->dispatch(new ReprocessDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));

        $view = $this->view();
        self::assertSame(DocumentStatus::Pending, $view->status);
        self::assertNull($view->failureReason);
        self::assertSame(2, $view->generation);
        self::assertEquals(new ProcessDocument(self::DOCUMENT, self::COMMERCIAL_MANAGER, 2), $this->queue->last());

        $event = $this->events->single(DocumentReprocessRequested::class);
        self::assertSame('failed', $event->previousStatus);
        self::assertSame(2, $event->generation);

        $this->process($this->queue->last());
        self::assertSame(DocumentStatus::Indexed, $this->view()->status);
    }

    public function testDocumentInProgressCannotBeReprocessed(): void
    {
        $this->upload();

        $this->expectException(InvalidStatusTransition::class);

        $this->dispatch(new ReprocessDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));
    }

    public function testEmployeeCannotDeleteOrReprocess(): void
    {
        $this->uploadAndIndex();
        $employee = $this->contextOf(self::COMMERCIAL_EMPLOYEE);

        foreach ([new DeleteDocument($employee, self::DOCUMENT), new ReprocessDocument($employee, self::DOCUMENT)] as $command) {
            try {
                $this->dispatch($command);
                self::fail(\sprintf('%s debe exigir ROLE_MANAGER.', $command::class));
            } catch (AccessDenied) {
            }
        }

        self::assertSame(DocumentStatus::Indexed, $this->view()->status);
        self::assertSame(2, $this->chunkCount());
    }

    public function testManagerOfAnotherDepartmentSeesTheDocumentAsMissing(): void
    {
        $this->uploadAndIndex();
        $outsider = $this->contextOf(self::TECHNICAL_MANAGER);

        foreach ([new DeleteDocument($outsider, self::DOCUMENT), new ReprocessDocument($outsider, self::DOCUMENT)] as $command) {
            try {
                $this->dispatch($command);
                self::fail(\sprintf('%s no debe alcanzar un documento de otro departamento.', $command::class));
            } catch (DocumentNotFound) {
            }
        }

        self::assertSame(DocumentStatus::Indexed, $this->view()->status);
        self::assertSame(2, $this->chunkCount());
        self::assertTrue($this->storage->exists(self::originalKey()));
    }

    public function testUnknownDocumentIsNotFound(): void
    {
        $this->expectException(DocumentNotFound::class);

        $this->dispatch(new DeleteDocument($this->contextOf(self::COMMERCIAL_MANAGER), '019b2000-0000-7000-8000-0000000000ff'));
    }
}
