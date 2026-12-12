<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Persistence;

use App\DocumentIngestion\Domain\Chunking\Chunk;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Embedding\Embedding;
use App\DocumentIngestion\Domain\Index\IndexedChunk;
use App\DocumentIngestion\Infrastructure\Persistence\Dbal\DbalChunkIndex;
use App\Shared\Application\Id\IdGenerator;
use App\Shared\Domain\Clock\Clock;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;

final class DbalChunkIndexTest extends DocumentPersistenceTestCase
{
    private const string DOC = '019b1000-0000-7000-8000-00000000c001';
    private const string OTHER_DOC = '019b1000-0000-7000-8000-00000000c002';

    private DbalChunkIndex $index;
    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();

        $ids = self::getContainer()->get(IdGenerator::class);
        $clock = self::getContainer()->get(Clock::class);
        \assert($ids instanceof IdGenerator && $clock instanceof Clock);
        $this->index = new DbalChunkIndex($this->connection, $ids, $clock);

        $this->document = self::document(self::DOC, self::COMMERCIAL, 'propuesta', 'Propuesta 2027.pdf');
        $this->insertDocument($this->document);
    }

    public function testStoresChunksWithTheDocumentDepartmentAndCitationMetadata(): void
    {
        $this->index->replaceForDocument($this->document, [
            self::indexed(0, 'Los precios no incluyen IVA.', ['Tarifas', 'Mantenimiento'], 2),
            self::indexed(1, 'Sin páginas en DOCX.', [], null),
        ]);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT department_id, chunk_index, content, section_path, page_start, page_end, token_count, metadata, vector_dims(embedding) AS dims FROM document_chunks WHERE document_id = ? ORDER BY chunk_index',
            [self::DOC],
        );

        self::assertCount(2, $rows);
        self::assertSame(self::COMMERCIAL, $rows[0]['department_id']);
        self::assertSame('Los precios no incluyen IVA.', $rows[0]['content']);
        self::assertSame('Tarifas › Mantenimiento', $rows[0]['section_path']);
        self::assertSame([2, 2], [$rows[0]['page_start'], $rows[0]['page_end']]);
        self::assertSame(10, $rows[0]['token_count']);
        self::assertSame(768, $rows[0]['dims']);
        // jsonb no conserva el orden de las claves.
        self::assertEquals(
            ['file_name' => 'Propuesta 2027.pdf', 'format' => 'pdf', 'section_path' => ['Tarifas', 'Mantenimiento']],
            json_decode((string) $rows[0]['metadata'], true),
        );
        self::assertNull($rows[1]['section_path']);
        self::assertSame([null, null], [$rows[1]['page_start'], $rows[1]['page_end']]);
    }

    public function testEmbeddingIsStoredAsSent(): void
    {
        $this->index->replaceForDocument($this->document, [self::indexed(0, 'Texto.', seed: 5)]);

        $stored = $this->connection->fetchOne('SELECT embedding::text FROM document_chunks WHERE document_id = ?', [self::DOC]);
        \assert(\is_string($stored));
        $values = json_decode($stored, true);
        \assert(\is_array($values));

        // pgvector guarda float4: se compara con la precisión de float4.
        foreach (self::vector(5) as $i => $expected) {
            self::assertEqualsWithDelta($expected, $values[$i], 1e-6);
        }
    }

    public function testReplaceRemovesThePreviousChunks(): void
    {
        $this->index->replaceForDocument($this->document, [self::indexed(0, 'Versión antigua uno.'), self::indexed(1, 'Versión antigua dos.'), self::indexed(2, 'Versión antigua tres.')]);
        $this->index->replaceForDocument($this->document, [self::indexed(0, 'Versión nueva.')]);

        self::assertSame(['Versión nueva.'], $this->connection->fetchFirstColumn('SELECT content FROM document_chunks WHERE document_id = ?', [self::DOC]));
    }

    public function testInsertsInSeveralBatches(): void
    {
        $chunks = array_map(static fn (int $i): IndexedChunk => self::indexed($i, 'Fragmento '.$i.'.'), range(0, 119));

        $this->index->replaceForDocument($this->document, $chunks);

        self::assertSame(120, $this->fetchInt('SELECT count(*) FROM document_chunks WHERE document_id = ?', self::DOC));
        self::assertSame(119, $this->fetchInt('SELECT max(chunk_index) FROM document_chunks WHERE document_id = ?', self::DOC));
    }

    public function testDeleteForDocumentOnlyTouchesThatDocument(): void
    {
        $other = self::document(self::OTHER_DOC, self::COMMERCIAL, 'otro');
        $this->insertDocument($other);
        $this->index->replaceForDocument($this->document, [self::indexed(0, 'Uno.')]);
        $this->index->replaceForDocument($other, [self::indexed(0, 'Otro.')]);

        $this->index->deleteForDocument(new DocumentId(self::DOC));

        self::assertSame(0, $this->fetchInt('SELECT count(*) FROM document_chunks WHERE document_id = ?', self::DOC));
        self::assertSame(1, $this->fetchInt('SELECT count(*) FROM document_chunks WHERE document_id = ?', self::OTHER_DOC));
    }

    /**
     * La FK compuesta impide guardar un fragmento con un departamento
     * distinto del de su documento, aunque se escriba sin la aplicación.
     */
    public function testChunkCannotBelongToAnotherDepartmentThanItsDocument(): void
    {
        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->connection->executeStatement(
            "INSERT INTO document_chunks (id, document_id, department_id, chunk_index, content, token_count, embedding, document_generation, created_at) VALUES (?, ?, ?, 0, 'x', 1, ?::vector, 1, now())",
            ['019b1000-0000-7000-8000-00000000f001', self::DOC, self::TECHNICAL, json_encode(self::vector(1))],
        );
    }

    public function testDeletingTheDocumentRowCascadesToItsChunks(): void
    {
        $this->index->replaceForDocument($this->document, [self::indexed(0, 'Uno.'), self::indexed(1, 'Dos.')]);

        $this->connection->executeStatement('DELETE FROM documents WHERE id = ?', [self::DOC]);

        self::assertSame(0, $this->fetchInt('SELECT count(*) FROM document_chunks'));
    }

    public function testColumnRejectsVectorsOfAnotherDimension(): void
    {
        $chunk = new IndexedChunk(new Chunk(0, 'Texto.', 'Texto.', 1, 1, 1, []), new Embedding([0.1, 0.2, 0.3], 3));

        try {
            $this->index->replaceForDocument($this->document, [$chunk]);
            self::fail('Se esperaba el rechazo de la dimensión.');
        } catch (DriverException $e) {
            self::assertStringContainsString('expected 768 dimensions', $e->getMessage());
        }
    }

    public function testFullTextSearchFindsTermsOfTheSectionPath(): void
    {
        $this->index->replaceForDocument($this->document, [
            self::indexed(0, 'Seis meses sobre la mano de obra.', ['Condiciones', 'Garantía']),
            self::indexed(1, 'Revisión trimestral de los equipos.', ['Alcance']),
        ]);

        // Solo el primer fragmento: "garantía" está en su sección, no en su texto.
        self::assertSame([0], $this->matching('garantías'));
        // El texto sigue indexado, con lematización en español.
        self::assertSame([1], $this->matching('revisiones trimestrales'));
    }

    public function testSectionMatchesRankAboveContentMatches(): void
    {
        $this->index->replaceForDocument($this->document, [
            self::indexed(0, 'Cualquier avería se factura aparte.', ['Condiciones']),
            self::indexed(1, 'Detalle de cada intervención.', ['Averías']),
        ]);

        $ranked = $this->connection->fetchFirstColumn(
            "SELECT chunk_index FROM document_chunks WHERE content_tsv @@ plainto_tsquery('spanish', 'avería') ORDER BY ts_rank(content_tsv, plainto_tsquery('spanish', 'avería')) DESC",
        );

        self::assertSame([1, 0], $ranked);
    }

    /**
     * @return list<int>
     */
    private function matching(string $query): array
    {
        return array_map(
            static fn (mixed $value): int => \is_int($value) ? $value : -1,
            $this->connection->fetchFirstColumn(
                "SELECT chunk_index FROM document_chunks WHERE content_tsv @@ plainto_tsquery('spanish', ?) ORDER BY chunk_index",
                [$query],
            ),
        );
    }
}
