<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Dbal;

use App\KnowledgeRetrieval\Domain\Search\ChunkId;
use App\KnowledgeRetrieval\Domain\Search\HybridChunkSearcher;
use App\KnowledgeRetrieval\Domain\Search\QueryEmbedding;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;
use App\KnowledgeRetrieval\Domain\Search\SearchQuery;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use App\KnowledgeRetrieval\Domain\Search\SourceDocumentId;
use App\Shared\Infrastructure\Persistence\Dbal\DbalRow;
use Doctrine\DBAL\Connection;

/**
 * Búsqueda híbrida en una sola consulta sobre searchable_chunks, la vista
 * pública de DocumentIngestion (D29).
 *
 * 1. allowed: los fragmentos de los departamentos autorizados. MATERIALIZED
 *    obliga a PostgreSQL a filtrar antes de calcular distancias (AGENTS.md,
 *    sección 4) y descarta el índice HNSW, que filtra después: con un
 *    departamento pequeño entre muchos fragmentos ajenos no encontraba
 *    ninguno (D31).
 * 2. semantic y lexical: los CANDIDATES mejores de cada búsqueda.
 * 3. fused: Reciprocal Rank Fusion, la suma de 1 / (RRF_K + posición). Los
 *    fragmentos con un código exacto suman además su posición léxica otra
 *    vez: el primero de ellos queda siempre por delante del resto.
 * 4. ranked: de cada texto repetido se queda solo la copia mejor situada.
 */
final readonly class PostgresHybridChunkSearcher implements HybridChunkSearcher
{
    private const int CANDIDATES = 40;
    private const int RRF_K = 60;

    /** Pesos de ts_rank para {D, C, B, A}: C es el nombre del archivo; B, el contenido; A, la sección. */
    private const string RANK_WEIGHTS = '{0.1, 0.6, 0.4, 1.0}';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function search(SearchQuery $query, ?QueryEmbedding $embedding): array
    {
        if (!$query->hasAuthorizedDepartments()) {
            return [];
        }

        $params = [
            // Los ids son UUID validados: el literal de array no necesita escapes.
            'departments' => '{'.implode(',', array_map(static fn (SourceDepartmentId $id): string => $id->value, $query->authorizedDepartments)).'}',
            'terms' => self::searchTerms($query->text),
        ];

        $modelFilter = '';
        $semantic = 'SELECT NULL::uuid AS chunk_id, NULL::bigint AS place WHERE false';
        $similarity = 'NULL::double precision';
        $vector = 'NULL::vector';
        if (null !== $embedding) {
            $params['model'] = $embedding->model;
            $params['vector'] = json_encode($embedding->values, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
            $vector = 'CAST(:vector AS vector)';
            $modelFilter = 'AND embedding_model = :model';
            $similarity = '1 - (c.embedding <=> (SELECT vector FROM input))';
            $semantic = \sprintf(<<<'SQL'
                SELECT chunk_id, row_number() OVER (ORDER BY distance, chunk_id) AS place
                FROM (
                    SELECT chunk_id, embedding <=> (SELECT vector FROM input) AS distance
                    FROM allowed ORDER BY distance, chunk_id LIMIT %d
                ) nearest
                SQL, self::CANDIDATES);
        }

        [$exactCondition, $codeParams] = self::exactCodeCondition($query->exactCodes);

        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                <<<'SQL'
                    WITH input AS MATERIALIZED (
                        SELECT kerno_search_query(:terms) AS terms, %1$s AS vector
                    ), allowed AS MATERIALIZED (
                        SELECT chunk_id, embedding, content_tsv
                        FROM searchable_chunks
                        WHERE department_id = ANY(CAST(:departments AS uuid[])) %2$s
                    ), exact AS MATERIALIZED (
                        SELECT c.chunk_id FROM allowed JOIN searchable_chunks c USING (chunk_id) WHERE %3$s
                    ), semantic AS (
                        %4$s
                    ), lexical AS (
                        SELECT chunk_id, exact, row_number() OVER (ORDER BY exact DESC, score DESC, chunk_id) AS place
                        FROM (
                            SELECT a.chunk_id, e.chunk_id IS NOT NULL AS exact,
                                   ts_rank('%5$s', a.content_tsv, i.terms) AS score
                            FROM allowed a CROSS JOIN input i LEFT JOIN exact e USING (chunk_id)
                            WHERE a.content_tsv @@ i.terms OR e.chunk_id IS NOT NULL
                            ORDER BY exact DESC, score DESC, chunk_id LIMIT %6$d
                        ) matching
                    ), fused AS (
                        SELECT chunk_id, COALESCE(l.exact, false) AS exact,
                               COALESCE(1.0 / (%7$d + s.place), 0) + COALESCE(1.0 / (%7$d + l.place), 0)
                               + CASE WHEN l.exact THEN 1.0 / (%7$d + l.place) ELSE 0 END AS rrf
                        FROM semantic s FULL JOIN lexical l USING (chunk_id)
                    ), ranked AS (
                        SELECT c.*, f.exact, f.rrf, %8$s AS similarity,
                               row_number() OVER (PARTITION BY c.content_hash ORDER BY f.rrf DESC, c.last_reprocess_failed, c.chunk_id) AS copy
                        FROM fused f JOIN searchable_chunks c USING (chunk_id)
                    )
                    SELECT chunk_id, document_id, department_id, document_title, document_format, document_generation,
                           source_type, external_id, page_start, section_path, content, content_hash,
                           similarity, exact, rrf, last_reprocess_failed
                    FROM ranked WHERE copy = 1 ORDER BY rrf DESC, chunk_id LIMIT %9$d
                    SQL,
                $vector,
                $modelFilter,
                $exactCondition,
                $semantic,
                self::RANK_WEIGHTS,
                self::CANDIDATES,
                self::RRF_K,
                $similarity,
                $query->limit,
            ),
            [...$params, ...$codeParams],
        );

        return array_map(self::toChunk(...), $rows);
    }

    /**
     * Un nombre de archivo en la pregunta («Tarifa_2026.xlsx») sería una sola
     * palabra para PostgreSQL. Se separa igual que en el índice.
     */
    private static function searchTerms(string $text): string
    {
        return preg_replace('/\.(?:pdf|docx|xlsx|pptx)\b/iu', '', str_replace('_', ' ', $text)) ?? $text;
    }

    /**
     * El índice de texto encuentra los candidatos, como frase o con los
     * separadores convertidos en espacios (nombres de archivo), y la
     * expresión regular confirma el código literal: el índice ignora las
     * palabras vacías, y para él «A-2026» y «DE-2026» son lo mismo.
     *
     * @param list<string> $codes
     *
     * @return array{string, array<string, string>}
     */
    private static function exactCodeCondition(array $codes): array
    {
        $conditions = [];
        $params = [];
        foreach ($codes as $i => $code) {
            $conditions[] = \sprintf(
                "((c.content_tsv @@ phraseto_tsquery('kerno_es', :code_%1\$d) OR c.content_tsv @@ phraseto_tsquery('kerno_es', :code_words_%1\$d))"
                ." AND concat_ws(' ', c.document_title, c.section_path, c.content) ~* :code_pattern_%1\$d)",
                $i,
            );
            $params['code_'.$i] = $code;
            $params['code_words_'.$i] = strtr($code, '_-./', '    ');
            $params['code_pattern_'.$i] = '(^|[^[:alnum:]])'.preg_quote($code).'($|[^[:alnum:]])';
        }

        return [[] === $conditions ? 'false' : implode(' OR ', $conditions), $params];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toChunk(array $row): RetrievedChunk
    {
        return new RetrievedChunk(
            new ChunkId(DbalRow::string($row['chunk_id'])),
            new SourceDocumentId(DbalRow::string($row['document_id'])),
            new SourceDepartmentId(DbalRow::string($row['department_id'])),
            DbalRow::string($row['document_title']),
            DbalRow::string($row['document_format']),
            DbalRow::int($row['document_generation']),
            DbalRow::string($row['source_type']),
            DbalRow::nullableString($row['external_id']),
            DbalRow::nullableInt($row['page_start']),
            DbalRow::nullableString($row['section_path']),
            DbalRow::string($row['content']),
            DbalRow::string($row['content_hash']),
            DbalRow::nullableFloat($row['similarity']),
            DbalRow::bool($row['exact']),
            DbalRow::float($row['rrf']),
            DbalRow::bool($row['last_reprocess_failed']),
        );
    }
}
