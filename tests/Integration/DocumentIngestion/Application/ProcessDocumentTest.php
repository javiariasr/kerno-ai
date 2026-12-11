<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application;

use App\DocumentIngestion\Application\Command\MarkDocumentFailed;
use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Command\ReprocessDocument;
use App\DocumentIngestion\Application\Event\DocumentIndexed;
use App\DocumentIngestion\Application\Event\DocumentIngestionFailed;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbedderUnavailable;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbeddingFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractorUnavailable;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\Tests\Support\DocumentIngestion\FakeEmbeddingGenerator;
use Symfony\Component\Messenger\MessageBusInterface;

final class ProcessDocumentTest extends DocumentApplicationTestCase
{
    public function testUploadedDocumentIsExtractedChunkedEmbeddedAndIndexed(): void
    {
        $this->uploadAndIndex();

        $view = $this->view();
        self::assertSame(DocumentStatus::Indexed, $view->status);
        self::assertSame(2, $view->chunkCount);
        self::assertSame(2, $view->pageCount);
        self::assertSame(1, $view->attempts);
        self::assertSame(FakeEmbeddingGenerator::MODEL, $view->embeddingModel);
        self::assertEquals(self::now(), $view->lastIndexedAt);

        self::assertSame(2, $this->chunkCount());
        $rows = $this->connection->fetchAllAssociative(
            'SELECT department_id, section_path, page_start, metadata FROM document_chunks WHERE document_id = ? ORDER BY chunk_index',
            [self::DOCUMENT],
        );
        self::assertSame(self::COMMERCIAL, $rows[0]['department_id']);
        self::assertStringContainsString('Propuesta 2027.pdf', (string) $rows[0]['metadata']);
        self::assertSame(2, $rows[1]['page_start']);

        // El texto que se vectoriza lleva el documento y la sección.
        self::assertStringStartsWith("Documento: Propuesta 2027.pdf\nSección: Condiciones", $this->embedder->received[0][0]);
        self::assertSame(1, $this->extractor->calls);
        self::assertNotNull($this->storage->getArtifact(self::extractionKey()));

        $event = $this->events->single(DocumentIndexed::class);
        self::assertSame(self::DOCUMENT, $event->documentId);
        self::assertSame(self::COMMERCIAL, $event->departmentId);
        self::assertSame(2, $event->chunkCount);
        self::assertSame(1, $event->generation);
        self::assertSame(self::COMMERCIAL_MANAGER, $event->actor->userId);
    }

    public function testRetryAfterOllamaIsDownReusesTheExtraction(): void
    {
        $this->upload();
        $message = $this->queue->last();
        $this->embedder->failWith(EmbedderUnavailable::unreachable('Connection refused'));

        try {
            $this->process($message);
            self::fail('El fallo transitorio debe llegar a Messenger para que reintente.');
        } catch (EmbedderUnavailable) {
        }
        self::assertSame(DocumentStatus::Embedding, $this->view()->status);
        self::assertSame(0, $this->chunkCount());
        self::assertSame([], $this->events->ofType(DocumentIngestionFailed::class));

        // Reintento de Messenger: el mismo mensaje.
        $this->process($message);

        self::assertSame(DocumentStatus::Indexed, $this->view()->status);
        self::assertSame(2, $this->view()->attempts);
        self::assertSame(1, $this->extractor->calls, 'El reintento no debe volver a llamar a Docling.');
        self::assertSame(2, $this->embedder->calls);
        self::assertSame(2, $this->chunkCount());
    }

    public function testDoclingUnavailableIsRetriedByMessenger(): void
    {
        $this->upload();
        $this->extractor->failWith(ExtractorUnavailable::timedOut(900));

        try {
            $this->process($this->queue->last());
            self::fail('Se esperaba ExtractorUnavailable.');
        } catch (ExtractorUnavailable) {
        }

        self::assertSame(DocumentStatus::Extracting, $this->view()->status);
        self::assertNull($this->storage->getArtifact(self::extractionKey()));

        $this->process($this->queue->last());
        self::assertSame(DocumentStatus::Indexed, $this->view()->status);
        self::assertSame(2, $this->extractor->calls);
    }

    public function testPermanentExtractionFailureMarksTheDocumentFailedWithoutRetry(): void
    {
        $this->upload();
        $this->extractor->failWith(ExtractionFailed::rejected('HTTP 422: archivo cifrado'));

        $this->process($this->queue->last());

        $view = $this->view();
        self::assertSame(DocumentStatus::Failed, $view->status);
        self::assertSame('extraction_failed', $view->failureReason);
        self::assertStringContainsString('archivo cifrado', (string) $view->failureDetail);

        $event = $this->events->single(DocumentIngestionFailed::class);
        self::assertSame('extraction_failed', $event->reason);
        self::assertSame(self::COMMERCIAL_MANAGER, $event->requestedBy);
        self::assertSame(self::COMMERCIAL_MANAGER, $event->actor?->userId);
        self::assertSame([], $this->events->ofType(DocumentIndexed::class));
    }

    public function testDocumentWithoutTextFailsAsEmptyContent(): void
    {
        $this->upload();
        $this->extractor->returns(new ExtractedDocument([], 1));

        $this->process($this->queue->last());

        self::assertSame('empty_content', $this->view()->failureReason);
        self::assertSame(0, $this->embedder->calls);
    }

    public function testPermanentEmbeddingFailureMarksTheDocumentFailed(): void
    {
        $this->upload();
        $this->embedder->failWith(EmbeddingFailed::rejected('HTTP 400: the input length exceeds the context length'));

        $this->process($this->queue->last());

        self::assertSame(DocumentStatus::Failed, $this->view()->status);
        self::assertSame('embedding_failed', $this->view()->failureReason);
        self::assertSame(0, $this->chunkCount());
    }

    public function testRepeatedMessageAfterIndexingDoesNothing(): void
    {
        $this->uploadAndIndex();
        $this->events->clear();

        $this->process($this->queue->last());

        self::assertSame(1, $this->extractor->calls);
        self::assertSame(1, $this->embedder->calls);
        self::assertSame([], $this->events->all());
        self::assertSame(1, $this->view()->attempts);
    }

    public function testStaleMessageFromAPreviousGenerationIsDiscarded(): void
    {
        $this->uploadAndIndex();
        $this->dispatch(new ReprocessDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));
        self::assertSame(2, $this->queue->last()->generation);

        // El mensaje de la generación 1 llega tarde (p. ej. un reintento).
        $this->process(new ProcessDocument(self::DOCUMENT, self::COMMERCIAL_MANAGER, 1));

        self::assertSame(DocumentStatus::Pending, $this->view()->status);
        self::assertSame(1, $this->extractor->calls);
        self::assertSame(2, $this->chunkCount(), 'Los fragmentos anteriores siguen hasta que se sustituyen.');

        $this->process($this->queue->last());

        $view = $this->view();
        self::assertSame(DocumentStatus::Indexed, $view->status);
        self::assertSame(2, $view->generation);
        self::assertSame(2, $this->extractor->calls, 'Una generación nueva vuelve a extraer.');
        self::assertSame(2, $this->chunkCount());
    }

    public function testUploaderWhoLostTheDepartmentCannotHaveTheDocumentIndexed(): void
    {
        $this->upload();
        $this->dispatch(new ReassignUserDepartments(self::admin(), self::COMMERCIAL_MANAGER, [self::TECHNICAL]));

        $this->process($this->queue->last());

        $view = $this->view(actorId: self::COMMERCIAL_EMPLOYEE);
        self::assertSame(DocumentStatus::Failed, $view->status);
        self::assertSame('uploader_not_authorized', $view->failureReason);
        self::assertSame(0, $this->extractor->calls);
        self::assertSame(0, $this->chunkCount());

        $event = $this->events->single(DocumentIngestionFailed::class);
        self::assertSame('uploader_not_authorized', $event->reason);
        self::assertSame([self::TECHNICAL], $event->actor?->departmentIds);
    }

    public function testDeactivatedUploaderCannotHaveTheDocumentIndexed(): void
    {
        $this->upload();
        $this->dispatch(new DeactivateUser(self::admin(), self::COMMERCIAL_MANAGER));

        $this->process($this->queue->last());

        self::assertSame('uploader_not_authorized', $this->view(actorId: self::COMMERCIAL_EMPLOYEE)->failureReason);
        $event = $this->events->single(DocumentIngestionFailed::class);
        self::assertNull($event->actor);
        self::assertSame(self::COMMERCIAL_MANAGER, $event->requestedBy);
    }

    public function testMarkDocumentFailedClosesADocumentLeftInProgress(): void
    {
        $this->upload();
        $this->extractor->failWith(ExtractorUnavailable::timedOut(900));
        try {
            $this->process($this->queue->last());
        } catch (ExtractorUnavailable) {
        }

        $this->ingestion()->dispatch(new MarkDocumentFailed(self::DOCUMENT, self::COMMERCIAL_MANAGER, 1, 'timeout', 'La extracción no terminó en 900 segundos.'));

        $view = $this->view();
        self::assertSame(DocumentStatus::Failed, $view->status);
        self::assertSame('timeout', $view->failureReason);
        self::assertSame('timeout', $this->events->single(DocumentIngestionFailed::class)->reason);
    }

    public function testMarkDocumentFailedIgnoresAnotherGenerationOrAFinishedDocument(): void
    {
        $this->uploadAndIndex();
        $this->events->clear();

        $this->ingestion()->dispatch(new MarkDocumentFailed(self::DOCUMENT, self::COMMERCIAL_MANAGER, 1, 'service_unavailable', 'Ollama no responde.'));
        $this->ingestion()->dispatch(new MarkDocumentFailed(self::DOCUMENT, self::COMMERCIAL_MANAGER, 7, 'service_unavailable', 'Ollama no responde.'));

        self::assertSame(DocumentStatus::Indexed, $this->view()->status);
        self::assertSame([], $this->events->all());
    }

    private function ingestion(): MessageBusInterface
    {
        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus;
    }
}
