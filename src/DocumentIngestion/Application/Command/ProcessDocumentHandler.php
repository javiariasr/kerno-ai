<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\DocumentIngestion\Application\Event\DocumentIndexed;
use App\DocumentIngestion\Application\Event\DocumentIngestionFailed;
use App\DocumentIngestion\Application\Processing\ExtractionArtifact;
use App\DocumentIngestion\Domain\Chunking\Chunk;
use App\DocumentIngestion\Domain\Chunking\ChunkingPolicy;
use App\DocumentIngestion\Domain\Chunking\StructuralChunker;
use App\DocumentIngestion\Domain\Chunking\TokenCounter;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\FailureReason;
use App\DocumentIngestion\Domain\Embedding\EmbeddingGenerator;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbedderUnavailable;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbeddingFailed;
use App\DocumentIngestion\Domain\Embedding\Exception\InvalidEmbedding;
use App\DocumentIngestion\Domain\Extraction\DocumentExtractor;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractorUnavailable;
use App\DocumentIngestion\Domain\Extraction\Exception\InvalidDocumentElement;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Index\ChunkIndex;
use App\DocumentIngestion\Domain\Index\IndexedChunk;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Application\Transaction\TransactionRunner;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Procesa un documento: extracción (Docling), fragmentación, embeddings
 * (Ollama) e indexado. Cada cambio de estado va en su propia transacción
 * corta; las llamadas a Docling y Ollama quedan fuera de ellas.
 *
 * - Fallo permanente (el mismo archivo volvería a fallar): el documento pasa
 *   a failed y el mensaje se da por tratado, sin excepción.
 * - Fallo transitorio (ExtractorUnavailable, EmbedderUnavailable): la
 *   excepción sube para que Messenger reintente. El reintento reutiliza
 *   extraction.json si la extracción ya terminó.
 * - Mensajes repetidos u obsoletos (documento borrado, ya indexado o
 *   fallido en esta generación, o reprocesado después): no hacen nada.
 */
#[AsMessageHandler(bus: 'ingestion.bus')]
final readonly class ProcessDocumentHandler
{
    public function __construct(
        private DocumentRepository $documents,
        private SecurityContextProvider $securityContexts,
        private DocumentStorage $storage,
        private DocumentExtractor $extractor,
        private TokenCounter $tokenCounter,
        private EmbeddingGenerator $embeddings,
        private ChunkIndex $chunks,
        private TransactionRunner $transactions,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws ExtractorUnavailable
     * @throws EmbedderUnavailable
     */
    public function __invoke(ProcessDocument $message): void
    {
        $document = $this->documents->ofId(new DocumentId($message->documentId));
        if (null === $document || !self::isProcessable($document, $message->generation)) {
            return;
        }

        $actor = $this->requester($message->requestedBy);
        if (null === $actor || !$actor->hasDepartment($document->departmentId()->value)) {
            $this->fail($document, $actor, $message->requestedBy, FailureReason::UploaderNotAuthorized, null === $actor
                ? \sprintf('El usuario %s ya no existe o está desactivado.', $message->requestedBy)
                : \sprintf('El usuario %s ya no pertenece al departamento del documento.', $actor->email));

            return;
        }

        try {
            $this->index($document, $actor, $message);
        } catch (ExtractionFailed $e) {
            $this->fail($document, $actor, $message->requestedBy, $e->reason, $e->getMessage());
        } catch (EmbeddingFailed $e) {
            $this->fail($document, $actor, $message->requestedBy, $e->reason, $e->getMessage());
        } catch (InvalidDocumentElement $e) {
            $this->fail($document, $actor, $message->requestedBy, FailureReason::ExtractionFailed, $e->getMessage());
        } catch (InvalidEmbedding $e) {
            $this->fail($document, $actor, $message->requestedBy, FailureReason::EmbeddingFailed, $e->getMessage());
        }
    }

    private function index(Document $document, SecurityContext $actor, ProcessDocument $message): void
    {
        $this->transactions->run(function () use ($document): void {
            $document->startExtraction($this->clock->now());
            $this->documents->save($document);
        });

        $extracted = $this->extract($document, $message->generation);

        $this->transactions->run(function () use ($document, $extracted): void {
            $document->startEmbedding($extracted->pageCount, $this->clock->now());
            $this->documents->save($document);
        });

        $chunker = new StructuralChunker($this->tokenCounter, ChunkingPolicy::default());
        $chunks = $chunker->chunk($extracted, $document->fileName());
        if ([] === $chunks) {
            throw ExtractionFailed::emptyContent();
        }

        $vectors = $this->embeddings->embedDocuments(array_map(static fn (Chunk $chunk): string => $chunk->embeddingText, $chunks));
        if (\count($vectors) !== \count($chunks)) {
            throw EmbeddingFailed::countMismatch(\count($chunks), \count($vectors));
        }
        $indexed = array_map(static fn (Chunk $chunk, $vector): IndexedChunk => new IndexedChunk($chunk, $vector), $chunks, $vectors);

        $this->transactions->run(function () use ($document, $indexed, $actor, $message): void {
            $now = $this->clock->now();
            $this->chunks->replaceForDocument($document, $indexed);
            $document->markIndexed(\count($indexed), $this->embeddings->model(), $now);
            $this->documents->save($document);

            $this->events->publish(new DocumentIndexed(
                $actor,
                $document->id()->value,
                $document->departmentId()->value,
                $document->fileName()->value,
                $message->generation,
                $document->chunkCount(),
                $document->pageCount(),
                $this->embeddings->model(),
                $now,
            ));
        });
    }

    private function extract(Document $document, int $generation): ExtractedDocument
    {
        $artifactKey = StorageKey::forArtifact($document->departmentId(), $document->id(), ExtractionArtifact::NAME);
        $stored = $this->storage->getArtifact($artifactKey);
        $reused = null === $stored ? null : ExtractionArtifact::decode($stored, $generation);
        if (null !== $reused) {
            return $reused;
        }

        $extracted = $this->extractor->extract($document->storageKey(), $document->format(), $document->fileName());
        if (!$extracted->hasContent()) {
            throw ExtractionFailed::emptyContent();
        }
        $this->storage->putArtifact($artifactKey, ExtractionArtifact::encode($extracted, $generation));

        return $extracted;
    }

    private function fail(Document $document, ?SecurityContext $actor, string $requestedBy, FailureReason $reason, string $detail): void
    {
        $this->transactions->run(function () use ($document, $actor, $requestedBy, $reason, $detail): void {
            $now = $this->clock->now();
            $document->fail($reason, $detail, $now);
            $this->documents->save($document);

            $this->events->publish(new DocumentIngestionFailed(
                $actor,
                $requestedBy,
                $document->id()->value,
                $document->departmentId()->value,
                $document->fileName()->value,
                $document->generation(),
                $document->attempts(),
                $reason->value,
                $document->failureDetail(),
                $now,
            ));
        });
    }

    private function requester(string $userId): ?SecurityContext
    {
        try {
            return $this->securityContexts->forUser($userId);
        } catch (NotAuthenticated) {
            return null;
        }
    }

    /**
     * Solo la generación vigente y mientras siga pendiente o a medias (un
     * reintento de Messenger encuentra el documento en extracting o
     * embedding).
     */
    private static function isProcessable(Document $document, int $generation): bool
    {
        return $document->isGeneration($generation) && \in_array(
            $document->status(),
            [DocumentStatus::Pending, DocumentStatus::Extracting, DocumentStatus::Embedding],
            true,
        );
    }
}
