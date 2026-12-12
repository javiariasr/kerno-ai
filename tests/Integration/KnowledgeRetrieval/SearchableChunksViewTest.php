<?php

declare(strict_types=1);

namespace App\Tests\Integration\KnowledgeRetrieval;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\FailureReason;
use App\DocumentIngestion\Domain\Document\FileName;

/**
 * Contrato público de DocumentIngestion para la búsqueda (D29, D30). Si este
 * test falla, KnowledgeRetrieval también tiene que cambiar.
 */
final class SearchableChunksViewTest extends SearchableChunksTestCase
{
    public function testColumnsAndTypes(): void
    {
        $columns = $this->connection->fetchAllKeyValue(
            "SELECT attname, format_type(atttypid, atttypmod) FROM pg_attribute WHERE attrelid = 'searchable_chunks'::regclass AND attnum > 0 ORDER BY attnum",
        );

        self::assertSame([
            'chunk_id' => 'uuid',
            'document_id' => 'uuid',
            'department_id' => 'uuid',
            'document_generation' => 'integer',
            'chunk_index' => 'integer',
            'document_title' => 'character varying(255)',
            'document_format' => 'character varying(10)',
            'source_type' => 'character varying(20)',
            'external_id' => 'character varying(255)',
            'page_start' => 'integer',
            'page_end' => 'integer',
            'section_path' => 'text',
            'content' => 'text',
            'content_hash' => 'text',
            'embedding' => 'vector(768)',
            'embedding_model' => 'character varying(100)',
            'content_tsv' => 'tsvector',
            'last_reprocess_failed' => 'boolean',
        ], $columns);
    }

    public function testExposesTheDataOfAnIndexedDocument(): void
    {
        $this->index([['content' => 'La cuota es de 450 €.', 'section' => ['Tarifas', 'Mantenimiento'], 'page' => 4]], fileName: 'Tarifa_2026.pdf');

        $row = $this->row();
        self::assertSame(self::COMMERCIAL, $row['department_id']);
        self::assertSame('Tarifa_2026.pdf', $row['document_title']);
        self::assertSame('pdf', $row['document_format']);
        self::assertSame('upload', $row['source_type']);
        self::assertNull($row['external_id']);
        self::assertSame([4, 4], [$row['page_start'], $row['page_end']]);
        self::assertSame('Tarifas › Mantenimiento', $row['section_path']);
        self::assertSame(hash('sha256', 'La cuota es de 450 €.'), $row['content_hash']);
        self::assertSame(self::MODEL, $row['embedding_model']);
        self::assertSame(1, $row['document_generation']);
        self::assertFalse($row['last_reprocess_failed']);
    }

    public function testDocumentNotYetIndexedIsNotExposed(): void
    {
        $this->insertDocument(self::document(self::DOC, self::COMMERCIAL, 'pendiente'));

        self::assertSame(0, $this->fetchInt('SELECT count(*) FROM searchable_chunks'));
    }

    /**
     * En producción el borrado elimina los fragmentos en la misma
     * transacción; la vista no depende de ello.
     */
    public function testDeletedDocumentIsNotExposedEvenIfItsChunksRemain(): void
    {
        $document = $this->index([['content' => 'Confidencial.']]);
        $document->delete(self::t0());
        $this->entityManager->flush();

        self::assertSame(1, $this->fetchInt('SELECT count(*) FROM document_chunks'));
        self::assertSame(0, $this->fetchInt('SELECT count(*) FROM searchable_chunks'));
    }

    /**
     * Con el contenido cambiado en el origen, el documento ya es de la
     * generación 2, pero lo que se busca y se cita sigue siendo la 1.
     */
    public function testReprocessingKeepsThePreviousChunksWithTheirOwnGeneration(): void
    {
        $document = $this->index([['content' => 'Versión antigua.']]);

        $document->replaceContent(new ContentHash(hash('sha256', 'nuevo')), 2000, self::t0(), new FileName('Documento nuevo.pdf'));
        $this->entityManager->flush();
        self::assertSame(2, $document->generation());
        $this->assertExposed('Versión antigua.', 1, false);

        $document->startExtraction(self::t0());
        $this->entityManager->flush();
        $this->assertExposed('Versión antigua.', 1, false);

        $document->startEmbedding(null, self::t0());
        $this->entityManager->flush();
        $this->assertExposed('Versión antigua.', 1, false);

        $document->fail(FailureReason::Timeout, 'Docling no responde.', self::t0());
        $this->entityManager->flush();
        $this->assertExposed('Versión antigua.', 1, true);

        $document->requestReprocess(self::t0());
        $this->process($document, [['content' => 'Versión nueva.']]);
        $this->assertExposed('Versión nueva.', 3, false);
    }

    private function assertExposed(string $content, int $generation, bool $failed): void
    {
        $row = $this->row();
        self::assertSame([$content, $generation, $failed], [$row['content'], $row['document_generation'], $row['last_reprocess_failed']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM searchable_chunks');
        self::assertCount(1, $rows);

        return $rows[0];
    }
}
