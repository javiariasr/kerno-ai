<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Chunking;

use App\DocumentIngestion\Domain\Chunking\ChunkingPolicy;
use App\DocumentIngestion\Domain\Chunking\Exception\InvalidChunkingPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChunkingPolicyTest extends TestCase
{
    public function testDefaultMatchesDecisionD5(): void
    {
        $policy = ChunkingPolicy::default();

        self::assertSame(650, $policy->targetTokens);
        self::assertSame(800, $policy->maxTokens);
        self::assertSame(0.12, $policy->overlapRatio);
        self::assertSame(78, $policy->overlapTokens());
    }

    /**
     * @return iterable<string, array{int, int, float}>
     */
    public static function invalidPolicies(): iterable
    {
        yield 'objetivo cero' => [0, 10, 0.1];
        yield 'máximo menor que el objetivo' => [100, 99, 0.1];
        yield 'solapamiento negativo' => [100, 100, -0.01];
        yield 'solapamiento de la mitad' => [100, 100, 0.5];
    }

    #[DataProvider('invalidPolicies')]
    public function testRejectsInvalidSizes(int $target, int $max, float $overlap): void
    {
        $this->expectException(InvalidChunkingPolicy::class);
        new ChunkingPolicy($target, $max, $overlap);
    }
}
