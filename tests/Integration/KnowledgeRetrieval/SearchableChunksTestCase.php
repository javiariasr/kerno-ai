<?php

declare(strict_types=1);

namespace App\Tests\Integration\KnowledgeRetrieval;

use App\DocumentIngestion\Domain\Chunking\Chunk;
use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Document\UploaderId;
use App\DocumentIngestion\Domain\Embedding\Embedding;
use App\DocumentIngestion\Domain\Index\IndexedChunk;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\DocumentIngestion\Infrastructure\Persistence\Dbal\DbalChunkIndex;
use App\KnowledgeRetrieval\Domain\Search\QueryEmbedding;
use App\Shared\Application\Id\IdGenerator;
use App\Shared\Domain\Clock\Clock;
use App\Tests\Integration\DocumentIngestion\Persistence\DocumentPersistenceTestCase;

/**
 * Documentos indexados con el dominio y el DbalChunkIndex reales de
 * DocumentIngestion, con vectores de similitud conocida: la pregunta es
 * siempre el primer eje y cada fragmento se coloca a la similitud pedida.
 */
abstract class SearchableChunksTestCase extends DocumentPersistenceTestCase
{
    protected const string MODEL = 'nomic-embed-text';
    protected const string DOC = '019b4000-0000-7000-8000-00000000d001';
    protected const string OTHER_DOC = '019b4000-0000-7000-8000-00000000d002';

    /**
     * @param list<array{content: string, similarity?: float, section?: list<string>, page?: int|null}> $chunks
     */
    protected function index(
        array $chunks,
        string $id = self::DOC,
        string $departmentId = self::COMMERCIAL,
        string $fileName = 'Documento.pdf',
        string $model = self::MODEL,
    ): Document {
        $documentId = new DocumentId($id);
        $department = new OwningDepartmentId($departmentId);
        $format = DocumentFormat::from(pathinfo($fileName, \PATHINFO_EXTENSION));
        $document = Document::upload(
            $documentId,
            $department,
            new UploaderId(self::UPLOADER),
            new FileName($fileName),
            $format,
            1000,
            new ContentHash(hash('sha256', $id)),
            StorageKey::forOriginal($department, $documentId, $format),
            self::t0(),
        );
        $this->entityManager->persist($document);
        $this->entityManager->flush();
        $this->process($document, $chunks, $model);

        return $document;
    }

    /**
     * @param list<array{content: string, similarity?: float, section?: list<string>, page?: int|null}> $chunks
     */
    protected function process(Document $document, array $chunks, string $model = self::MODEL): void
    {
        $document->startExtraction(self::t0());
        $document->startEmbedding(null, self::t0());

        $ids = self::getContainer()->get(IdGenerator::class);
        $clock = self::getContainer()->get(Clock::class);
        \assert($ids instanceof IdGenerator && $clock instanceof Clock);

        $indexed = [];
        foreach ($chunks as $i => $chunk) {
            $page = \array_key_exists('page', $chunk) ? $chunk['page'] : 1;
            $indexed[] = new IndexedChunk(
                new Chunk($i, $chunk['content'], $chunk['content'], 10, $page, $page, $chunk['section'] ?? []),
                new Embedding(self::vectorAt($chunk['similarity'] ?? 0.1), self::DIMENSIONS),
            );
        }
        \assert([] !== $indexed);

        (new DbalChunkIndex($this->connection, $ids, $clock))->replaceForDocument($document, $indexed);
        $document->markIndexed(\count($indexed), $model, self::t0());
        $this->entityManager->flush();
    }

    protected static function queryEmbedding(string $model = self::MODEL): QueryEmbedding
    {
        return new QueryEmbedding(self::vectorAt(1.0), self::DIMENSIONS, $model);
    }

    /**
     * Vector unitario cuyo coseno con el primer eje es $similarity.
     *
     * @return list<float>
     */
    protected static function vectorAt(float $similarity): array
    {
        return [$similarity, sqrt(max(0.0, 1 - $similarity ** 2)), ...array_fill(0, self::DIMENSIONS - 2, 0.0)];
    }
}
