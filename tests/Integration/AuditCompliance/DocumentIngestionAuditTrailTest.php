<?php

declare(strict_types=1);

namespace App\Tests\Integration\AuditCompliance;

use App\DocumentIngestion\Application\Command\DeleteDocument;
use App\DocumentIngestion\Application\Command\MarkDocumentFailed;
use App\DocumentIngestion\Application\Command\ReprocessDocument;
use App\DocumentIngestion\Application\Event\DocumentIndexed;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractorUnavailable;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\Tests\Integration\DocumentIngestion\Application\DocumentApplicationTestCase;
use App\Tests\Support\DocumentIngestion\FakeEmbeddingGenerator;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Cada paso del ciclo de vida de un documento deja su fila en audit_logs,
 * con la copia de los departamentos del actor en ese momento.
 */
final class DocumentIngestionAuditTrailTest extends DocumentApplicationTestCase
{
    private const string CONTENT = '%PDF-1.7 propuesta comercial';

    public function testUploadIsAudited(): void
    {
        $this->upload(self::CONTENT);

        $row = AuditLogRows::single($this->connection, 'DOCUMENT_UPLOADED');
        self::assertSame(self::DOCUMENT, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame('jefa.comercial@empresa.es', $row['user_email']);
        self::assertSame([self::COMMERCIAL], $row['department_ids_snapshot']);
        self::assertEquals(self::now(), new \DateTimeImmutable($row['timestamp_utc']));
        self::assertSame([
            'content_hash' => hash('sha256', self::CONTENT),
            'department_id' => self::COMMERCIAL,
            'file_name' => 'Propuesta 2027.pdf',
            'format' => 'pdf',
            'size_bytes' => \strlen(self::CONTENT),
            'source' => 'upload',
        ], self::sorted($row['metadata']));
    }

    public function testIndexingIsAuditedWithTheRequester(): void
    {
        $this->uploadAndIndex();

        $row = AuditLogRows::single($this->connection, 'DOCUMENT_INDEXED');
        self::assertSame(self::DOCUMENT, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame([self::COMMERCIAL], $row['department_ids_snapshot']);
        self::assertSame([
            'chunk_count' => 2,
            'department_id' => self::COMMERCIAL,
            'embedding_model' => FakeEmbeddingGenerator::MODEL,
            'file_name' => 'Propuesta 2027.pdf',
            'generation' => 1,
            'page_count' => 2,
        ], self::sorted($row['metadata']));
    }

    public function testReprocessAndItsNewIndexingAreAudited(): void
    {
        $this->uploadAndIndex();

        $this->dispatch(new ReprocessDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));
        $this->process($this->queue->last());

        $row = AuditLogRows::single($this->connection, 'DOCUMENT_REPROCESS_REQUESTED');
        self::assertSame(self::DOCUMENT, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame([self::COMMERCIAL], $row['department_ids_snapshot']);
        self::assertSame([
            'department_id' => self::COMMERCIAL,
            'file_name' => 'Propuesta 2027.pdf',
            'new_generation' => 2,
            'previous_status' => 'indexed',
        ], self::sorted($row['metadata']));

        $indexed = AuditLogRows::all($this->connection, 'DOCUMENT_INDEXED');
        self::assertSame([1, 2], array_map(static fn (array $r): mixed => $r['metadata']['generation'], $indexed));
    }

    public function testDeletionIsAudited(): void
    {
        $this->uploadAndIndex();

        $this->dispatch(new DeleteDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));

        $row = AuditLogRows::single($this->connection, 'DOCUMENT_DELETED');
        self::assertSame(self::DOCUMENT, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame([self::COMMERCIAL], $row['department_ids_snapshot']);
        self::assertSame([
            'deleted_chunk_count' => 2,
            'department_id' => self::COMMERCIAL,
            'file_name' => 'Propuesta 2027.pdf',
            'previous_status' => 'indexed',
        ], self::sorted($row['metadata']));
    }

    public function testPermanentFailureIsAuditedWithTheRequester(): void
    {
        $this->upload();
        $this->extractor->failWith(ExtractionFailed::rejected('HTTP 422: archivo cifrado'));

        $this->process($this->queue->last());

        $row = AuditLogRows::single($this->connection, 'DOCUMENT_INGESTION_FAILED');
        self::assertSame(self::DOCUMENT, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame([self::COMMERCIAL], $row['department_ids_snapshot']);
        $metadata = self::sorted($row['metadata']);
        self::assertSame(1, $metadata['attempts']);
        self::assertSame(self::COMMERCIAL, $metadata['department_id']);
        self::assertSame('extraction_failed', $metadata['failure_reason']);
        self::assertIsString($metadata['failure_detail']);
        self::assertStringContainsString('archivo cifrado', $metadata['failure_detail']);
        self::assertSame(1, $metadata['generation']);
        self::assertSame(self::COMMERCIAL_MANAGER, $metadata['requested_by']);
    }

    public function testFailureOfADeactivatedUploaderIsAuditedAsAnonymous(): void
    {
        $this->upload();
        $this->dispatch(new DeactivateUser(self::admin(), self::COMMERCIAL_MANAGER));

        $this->process($this->queue->last());

        $row = AuditLogRows::single($this->connection, 'DOCUMENT_INGESTION_FAILED');
        self::assertSame(self::DOCUMENT, $row['resource_id']);
        self::assertNull($row['user_id']);
        self::assertNull($row['user_email']);
        self::assertSame([], $row['department_ids_snapshot']);
        self::assertSame('uploader_not_authorized', $row['metadata']['failure_reason']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['metadata']['requested_by']);
        self::assertSame(self::COMMERCIAL, $row['metadata']['department_id']);
        self::assertSame(0, $row['metadata']['attempts']);
    }

    public function testExhaustedRetriesAreAudited(): void
    {
        $this->upload();
        $this->extractor->failWith(ExtractorUnavailable::timedOut(900));
        try {
            $this->process($this->queue->last());
        } catch (ExtractorUnavailable) {
        }

        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new MarkDocumentFailed(self::DOCUMENT, self::COMMERCIAL_MANAGER, 1, 'timeout', 'La extracción no terminó en 900 segundos.'));

        $row = AuditLogRows::single($this->connection, 'DOCUMENT_INGESTION_FAILED');
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame('timeout', $row['metadata']['failure_reason']);
        self::assertSame(1, $row['metadata']['attempts']);
    }

    public function testWithoutItsAuditRowTheIndexingIsNotConfirmed(): void
    {
        $this->upload();
        // Falla la publicación tras escribir el registro: la transacción
        // final del worker se deshace entera.
        $this->events->failOn(DocumentIndexed::class);

        try {
            $this->process($this->queue->last());
            self::fail('Se esperaba el fallo simulado.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Fallo simulado', $e->getMessage());
        }

        self::assertSame([], AuditLogRows::all($this->connection, 'DOCUMENT_INDEXED'));
        self::assertSame(DocumentStatus::Embedding, $this->view()->status);
        self::assertSame(0, $this->chunkCount());
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $metadata): array
    {
        ksort($metadata);

        return $metadata;
    }
}
