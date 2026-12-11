<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Embedding;

use App\DocumentIngestion\Domain\Embedding\Embedding;
use App\DocumentIngestion\Domain\Embedding\Exception\InvalidEmbedding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmbeddingTest extends TestCase
{
    public function testKeepsValuesAsFloats(): void
    {
        $embedding = new Embedding([0.25, -1, 0], 3);

        self::assertSame([0.25, -1.0, 0.0], $embedding->values);
        self::assertSame(3, $embedding->dimensions());
    }

    public function testAcceptsTheConfiguredDimensions(): void
    {
        self::assertSame(768, (new Embedding(array_fill(0, 768, 0.01), 768))->dimensions());
    }

    /**
     * @return iterable<string, array{list<float|int>, int}>
     */
    public static function invalidVectors(): iterable
    {
        yield 'menos dimensiones' => [[0.1, 0.2], 3];
        yield 'más dimensiones' => [[0.1, 0.2, 0.3, 0.4], 3];
        yield 'vacío' => [[], 0];
        yield 'NaN' => [[0.1, \NAN, 0.3], 3];
        yield 'infinito' => [[0.1, \INF, 0.3], 3];
        yield 'menos infinito' => [[-\INF, 0.2, 0.3], 3];
        yield 'todo ceros' => [[0, 0.0, -0.0], 3];
    }

    /**
     * @param list<float|int> $values
     */
    #[DataProvider('invalidVectors')]
    public function testRejectsInvalidVectors(array $values, int $dimensions): void
    {
        $this->expectException(InvalidEmbedding::class);
        new Embedding($values, $dimensions);
    }
}
