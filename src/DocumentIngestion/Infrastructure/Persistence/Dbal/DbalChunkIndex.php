<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Dbal;

use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Index\ChunkIndex;
use App\DocumentIngestion\Domain\Index\IndexedChunk;
use App\Shared\Application\Id\IdGenerator;
use App\Shared\Domain\Clock\Clock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Escribe document_chunks con SQL directo: DBAL no conoce el tipo vector. El
 * embedding se envía como texto '[x,y,…]' y se convierte con ::vector; la
 * columna vector(768) rechaza cualquier otra dimensión.
 */
final readonly class DbalChunkIndex implements ChunkIndex
{
    /** Filas por INSERT: con 768 floats en texto, cada fila ocupa ~10 KB. */
    private const int BATCH_SIZE = 50;

    private const string COLUMNS = 'id, document_id, department_id, chunk_index, content, section_path, page_start, page_end, token_count, embedding, metadata, document_generation, created_at';
    private const string ROW = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?::vector, ?::jsonb, ?, ?)';

    public function __construct(
        private Connection $connection,
        private IdGenerator $ids,
        private Clock $clock,
    ) {
    }

    public function replaceForDocument(Document $document, array $chunks): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:sP');
        $metadata = [
            'file_name' => $document->fileName()->value,
            'format' => $document->format()->value,
        ];

        // Dentro de la transacción del llamante es un savepoint; fuera, una
        // transacción propia. En ambos casos el cambio es atómico.
        $this->connection->transactional(function (Connection $connection) use ($document, $chunks, $now, $metadata): void {
            $connection->executeStatement('DELETE FROM document_chunks WHERE document_id = ?', [$document->id()->value]);

            foreach (array_chunk($chunks, self::BATCH_SIZE) as $batch) {
                $params = [];
                $types = [];
                foreach ($batch as $indexed) {
                    array_push($params, ...$this->row($indexed, $document, $metadata, $now));
                    array_push($types, ...self::rowTypes());
                }

                $connection->executeStatement(
                    \sprintf('INSERT INTO document_chunks (%s) VALUES %s', self::COLUMNS, implode(', ', array_fill(0, \count($batch), self::ROW))),
                    $params,
                    $types,
                );
            }
        });
    }

    public function deleteForDocument(DocumentId $documentId): void
    {
        $this->connection->executeStatement('DELETE FROM document_chunks WHERE document_id = ?', [$documentId->value]);
    }

    /**
     * @param array{file_name: string, format: string} $documentMetadata
     *
     * @return list<string|int|null>
     */
    private function row(IndexedChunk $indexed, Document $document, array $documentMetadata, string $now): array
    {
        $chunk = $indexed->chunk;

        return [
            $this->ids->next(),
            $document->id()->value,
            $document->departmentId()->value,
            $chunk->index,
            $chunk->content,
            $chunk->sectionLabel(),
            $chunk->pageStart,
            $chunk->pageEnd,
            $chunk->tokenCount,
            json_encode($indexed->embedding->values, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION),
            json_encode([...$documentMetadata, 'section_path' => $chunk->sectionPath], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            $document->generation(),
            $now,
        ];
    }

    /**
     * @return list<ParameterType>
     */
    private static function rowTypes(): array
    {
        return [
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::INTEGER,
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::INTEGER,
            ParameterType::INTEGER,
            ParameterType::INTEGER,
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::INTEGER,
            ParameterType::STRING,
        ];
    }
}
