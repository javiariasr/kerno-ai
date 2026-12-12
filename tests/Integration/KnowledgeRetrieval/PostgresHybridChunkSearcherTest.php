<?php

declare(strict_types=1);

namespace App\Tests\Integration\KnowledgeRetrieval;

use App\DocumentIngestion\Domain\Document\FailureReason;
use App\KnowledgeRetrieval\Domain\Search\HybridChunkSearcher;
use App\KnowledgeRetrieval\Domain\Search\QueryEmbedding;
use App\KnowledgeRetrieval\Domain\Search\RelevancePolicy;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;
use App\KnowledgeRetrieval\Domain\Search\SearchQuery;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use App\KnowledgeRetrieval\Infrastructure\Persistence\Dbal\PostgresHybridChunkSearcher;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class PostgresHybridChunkSearcherTest extends SearchableChunksTestCase
{
    private HybridChunkSearcher $searcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->searcher = new PostgresHybridChunkSearcher($this->connection);
    }

    public function testReturnsEverythingNeededToCite(): void
    {
        $this->index([['content' => 'La cuota mensual es de 450 €.', 'similarity' => 0.8, 'section' => ['Mantenimiento'], 'page' => 4]], fileName: 'Tarifa_2026.xlsx');

        $chunk = $this->search('¿Cuál es la cuota mensual?')[0];

        self::assertSame(self::DOC, $chunk->documentId->value);
        self::assertSame(self::COMMERCIAL, $chunk->departmentId->value);
        self::assertSame('Tarifa_2026.xlsx', $chunk->documentTitle);
        self::assertSame('Hoja Mantenimiento', $chunk->locationLabel());
        self::assertSame(1, $chunk->documentGeneration);
        self::assertSame('upload', $chunk->sourceType);
        self::assertSame(hash('sha256', $chunk->content), $chunk->contentHash);
        self::assertEqualsWithDelta(0.8, $chunk->similarity, 1e-5);
        self::assertFalse($chunk->exactCodeMatch);
        self::assertFalse($chunk->staleWarning);
        // Primero en las dos búsquedas.
        self::assertEqualsWithDelta(2 / 61, $chunk->rrfScore, 1e-9);
    }

    // Aislamiento por departamento

    public function testNeverReturnsChunksOfOtherDepartments(): void
    {
        $secret = 'El bono de dirección REF-2026/0099 es de 30.000 euros.';
        $this->index([['content' => $secret, 'similarity' => 1.0]], self::OTHER_DOC, self::TECHNICAL, 'Bono.pdf');
        $this->index([['content' => 'El bono de transporte.', 'similarity' => 0.2]]);

        $question = 'bono de dirección REF-2026/0099';
        self::assertSame(['El bono de transporte.'], $this->contents($this->search($question)));
        self::assertSame(['El bono de transporte.'], $this->contents($this->search($question, embedding: null)));
        self::assertSame($secret, $this->search($question, [self::TECHNICAL])[0]->content);
        self::assertCount(2, $this->search($question, [self::COMMERCIAL, self::TECHNICAL]));
    }

    public function testWithoutAuthorizedDepartmentsTheDatabaseIsNotQueried(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method(self::anything());

        self::assertSame([], (new PostgresHybridChunkSearcher($connection))->search(new SearchQuery('hola', []), self::queryEmbedding()));
    }

    /**
     * El caso en el que HNSW no encontraba nada (D31): 20.000 fragmentos
     * ajenos, todos más parecidos a la pregunta, frente a los 5 del
     * departamento. La pregunta no comparte ninguna palabra con ellos, para
     * que solo pueda encontrarlos la búsqueda semántica.
     */
    public function testSmallDepartmentAmongThousandsOfForeignChunksFindsAllItsOwn(): void
    {
        $this->index([['content' => 'cuota ajena', 'similarity' => 0.99]], self::OTHER_DOC, self::TECHNICAL, 'Ajeno.pdf');
        $own = ['cuota uno', 'cuota dos', 'cuota tres', 'cuota cuatro', 'cuota cinco'];
        $this->index(array_map(static fn (string $content): array => ['content' => $content, 'similarity' => 0.3], $own));
        // Insertar sin el índice HNSW y crearlo después tarda mucho menos.
        // DAMA deshace el DDL al terminar el test.
        $this->connection->executeStatement('DROP INDEX idx_document_chunks_embedding');
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO document_chunks (id, document_id, department_id, chunk_index, content, token_count, embedding, document_generation, created_at)
                SELECT gen_random_uuid(), document_id, department_id, n, 'cuota ajena ' || n, 3, embedding, 1, created_at
                FROM document_chunks CROSS JOIN generate_series(1, 20000) n WHERE document_id = ?
                SQL,
            [self::OTHER_DOC],
        );
        $this->connection->executeStatement('CREATE INDEX idx_document_chunks_embedding ON document_chunks USING hnsw (embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64)');
        $this->connection->executeStatement('ANALYZE document_chunks');

        $found = $this->contents($this->search('¿Cuánto pago al mes?'));

        self::assertEqualsCanonicalizing($own, $found);
    }

    // Parte léxica: en estos tests la similitud es siempre baja

    #[DataProvider('spellings')]
    public function testAccentsAndPluralsDoNotMatter(string $content, string $question): void
    {
        $this->index([['content' => 'Texto sin relación alguna.'], ['content' => $content]]);

        self::assertSame([$content], $this->contents($this->search($question, embedding: null)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function spellings(): iterable
    {
        yield 'García / Garcia' => ['Contrato de Ana García.', '¿Qué firmó Garcia?'];
        yield 'Garcia / García' => ['Contrato de Ana Garcia.', '¿Qué firmó García?'];
        yield 'instalaciones / instalación' => ['Revisamos las instalaciones.', '¿Cuánto cuesta la instalación?'];
        yield 'instalación / instalacion' => ['Coste de la instalación.', 'coste instalacion'];
        yield 'tildes descompuestas' => ["Contrato de Ana Garci\u{0301}a.", 'García'];
    }

    public function testNaturalQuestionDoesNotNeedEveryWord(): void
    {
        $this->index([['content' => 'Las vacaciones se solicitan en el portal del empleado.']]);

        self::assertCount(1, $this->search('¿Cómo funciona exactamente el proceso para solicitar vacaciones?', embedding: null));
    }

    /**
     * PostgreSQL no tiene por vacías las formas con tilde: «cómo» coincidía
     * con cualquier sección titulada «¿Cómo…?» y la ponía por delante.
     */
    #[DataProvider('questionWords')]
    public function testQuestionWordsAreNotSearchTerms(string $word): void
    {
        $this->index([
            ['content' => \sprintf('%s %s', $word, $word), 'section' => [\sprintf('¿%s evaluar modelos?', $word)]],
            ['content' => 'Acceso a Swing por VDI.'],
        ]);

        self::assertSame(['Acceso a Swing por VDI.'], $this->contents($this->search(\sprintf('¿%s Swing?', $word), embedding: null)));
        self::assertSame([], $this->search(\sprintf('¿%s?', $word), embedding: null));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function questionWords(): iterable
    {
        foreach (['Cómo', 'Como', 'Cuál', 'Cuáles', 'Cuándo', 'Cuánto', 'Cuántas', 'Cuantos', 'Dónde', 'Adónde', 'Qué', 'Quién', 'Quiénes'] as $word) {
            yield $word => [$word];
        }
    }

    #[DataProvider('fileNameQuestions')]
    public function testFindsADocumentByItsFileName(string $fileName, string $question): void
    {
        $this->index([['content' => 'Filtro de aire: 12 euros.']], self::OTHER_DOC, fileName: 'Otro.pdf');
        $this->index([['content' => 'Filtro de aceite: 15 euros.']], fileName: $fileName);

        self::assertSame(['Filtro de aceite: 15 euros.'], $this->contents($this->search($question, embedding: null)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fileNameQuestions(): iterable
    {
        yield 'guion bajo' => ['Tarifa_2026.xlsx', 'Tarifa 2026'];
        yield 'guion' => ['Tarifa-2026.xlsx', 'tarifas del 2026'];
        yield 'nombre literal' => ['Tarifa_2026.xlsx', 'Abre Tarifa_2026.xlsx'];
        yield 'tildes' => ['Garantía_general.pdf', 'garantia'];
    }

    public function testEmptyLexicalQueryStillSearchesByMeaning(): void
    {
        $this->index([['content' => 'Algo.', 'similarity' => 0.9]]);

        self::assertCount(1, $this->search('¿y la de él?'));
        self::assertSame([], $this->search('¿y la de él?', embedding: null));
    }

    // Códigos exactos

    /**
     * 60 fragmentos más parecidos ocupan todos los candidatos semánticos; el
     * del código está por debajo del umbral y aun así sale el primero.
     */
    #[DataProvider('codes')]
    public function testExactCodeComesFirstBelowTheSemanticThreshold(string $content, string $question): void
    {
        $noise = array_map(
            static fn (int $i): array => ['content' => \sprintf('Presupuesto y contrato del cliente número %d.', $i), 'similarity' => 0.6],
            range(1, 60),
        );
        $this->index($noise, self::OTHER_DOC, fileName: 'Ruido.pdf');
        $this->index([['content' => $content, 'similarity' => 0.05]]);

        $chunks = $this->search($question);

        self::assertCount(6, $chunks);
        self::assertSame($content, $chunks[0]->content);
        self::assertTrue($chunks[0]->exactCodeMatch);
        self::assertLessThan(RelevancePolicy::DEFAULT_THRESHOLD, $chunks[0]->similarity);
        self::assertTrue((new RelevancePolicy())->accepts($chunks[0]));
        self::assertFalse($chunks[1]->exactCodeMatch);
        self::assertFalse((new RelevancePolicy())->accepts($chunks[1]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function codes(): iterable
    {
        yield 'CIF' => ['Suministros Norte, S.L. (CIF B12345678).', '¿Qué contrato tiene el cliente con CIF b12345678?'];
        yield 'referencia' => ['Ref.: PRE-2026/0145, válido 30 días.', 'Importe del presupuesto PRE-2026/0145'];
        yield 'SKU' => ['AX-200B: 12 euros.', '¿Cuánto vale en el contrato el AX-200B?'];
    }

    public function testCodeInTheFileNameCounts(): void
    {
        $this->index([['content' => 'Condiciones generales.']], fileName: 'Oferta_PRE-2026-0145.pdf');

        self::assertTrue($this->search('PRE-2026-0145')[0]->exactCodeMatch);
    }

    /**
     * El índice de texto descarta «DE» por ser palabra vacía, así que para él
     * DE-20261 y A-20261 son lo mismo. Y B1234567 no es B12345678.
     */
    public function testSimilarCodesAreNotExact(): void
    {
        $this->index([['content' => 'Pieza A-20261 del cliente B12345678.']]);

        self::assertFalse($this->search('pieza DE-20261')[0]->exactCodeMatch);
        self::assertFalse($this->search('cliente B1234567')[0]->exactCodeMatch);
        self::assertTrue($this->search('pieza A-20261')[0]->exactCodeMatch);
    }

    // Fusión, duplicados y límite

    public function testFusionPrefersWhatBothSearchesFind(): void
    {
        $this->index([
            ['content' => 'Solo parecido.', 'similarity' => 0.80],
            ['content' => 'Parecido y con la palabra cuota.', 'similarity' => 0.79],
            ['content' => 'Otro texto.', 'similarity' => 0.10],
        ]);

        self::assertSame('Parecido y con la palabra cuota.', $this->search('cuota')[0]->content);
    }

    public function testRepeatedTextAppearsOnceWithoutTakingPlacesFromTheLimit(): void
    {
        $this->index([
            ['content' => 'La cuota es 450.', 'similarity' => 0.9],
            ['content' => 'La cuota es 450.', 'similarity' => 0.9],
            ['content' => 'La cuota sube en 2027.', 'similarity' => 0.7],
        ]);
        $this->index([['content' => 'La cuota es 450.', 'similarity' => 0.9]], self::OTHER_DOC, self::TECHNICAL);

        $chunks = $this->search('cuota', [self::COMMERCIAL, self::TECHNICAL], limit: 2);

        self::assertEqualsCanonicalizing(['La cuota es 450.', 'La cuota sube en 2027.'], $this->contents($chunks));
    }

    public function testChunksOfAnotherEmbeddingModelAreNotCompared(): void
    {
        $this->index([['content' => 'La cuota es 450.', 'similarity' => 0.9]], model: 'bge-m3');

        self::assertSame([], $this->search('cuota'));
        self::assertCount(1, $this->search('cuota', embedding: self::queryEmbedding('bge-m3')));
    }

    public function testLexicalOnlySearchHasNoSimilarity(): void
    {
        $this->index([['content' => 'La cuota es 450.', 'similarity' => 0.9]]);

        self::assertNull($this->search('cuota', embedding: null)[0]->similarity);
    }

    // Disponibilidad durante un reproceso (D30)

    public function testDocumentStaysSearchableWhileReprocessedAndWarnsIfItFails(): void
    {
        $document = $this->index([['content' => 'La cuota es 450.', 'similarity' => 0.9]]);

        $document->requestReprocess(self::t0());
        $this->entityManager->flush();
        $pending = $this->search('cuota');
        self::assertSame(['La cuota es 450.'], $this->contents($pending));
        self::assertSame(1, $pending[0]->documentGeneration);
        self::assertFalse($pending[0]->staleWarning);

        $document->fail(FailureReason::ServiceUnavailable, 'Ollama no responde.', self::t0());
        $this->entityManager->flush();
        self::assertTrue($this->search('cuota')[0]->staleWarning);

        $document->delete(self::t0());
        $this->entityManager->flush();
        self::assertSame([], $this->search('cuota'));
    }

    /**
     * @param list<string> $departments
     *
     * @return list<RetrievedChunk>
     */
    private function search(string $text, array $departments = [self::COMMERCIAL], int $limit = 6, QueryEmbedding|false|null $embedding = false): array
    {
        return $this->searcher->search(
            new SearchQuery($text, array_map(static fn (string $id): SourceDepartmentId => new SourceDepartmentId($id), $departments), $limit),
            false === $embedding ? self::queryEmbedding() : $embedding,
        );
    }

    /**
     * @param list<RetrievedChunk> $chunks
     *
     * @return list<string>
     */
    private function contents(array $chunks): array
    {
        return array_map(static fn (RetrievedChunk $chunk): string => $chunk->content, $chunks);
    }
}
