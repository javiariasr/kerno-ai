<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Search;

use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidQueryEmbedding;
use App\KnowledgeRetrieval\Domain\Search\QueryEmbedding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueryEmbeddingTest extends TestCase
{
    public function testKeepsTheValuesAndTheModel(): void
    {
        $embedding = new QueryEmbedding([1, 0.5], 2, 'nomic-embed-text');

        self::assertSame([1.0, 0.5], $embedding->values);
        self::assertSame('nomic-embed-text', $embedding->model);
    }

    /**
     * @param list<float|int> $values
     */
    #[DataProvider('invalidVectors')]
    public function testRejectsVectorsThatCannotBeCompared(array $values): void
    {
        $this->expectException(InvalidQueryEmbedding::class);

        new QueryEmbedding($values, 2, 'nomic-embed-text');
    }

    /**
     * @return iterable<string, array{list<float|int>}>
     */
    public static function invalidVectors(): iterable
    {
        yield 'dimensiones' => [[0.1]];
        yield 'infinito' => [[0.1, \INF]];
        yield 'NaN' => [[\NAN, 0.1]];
        yield 'nulo' => [[0, 0.0]];
    }
}
