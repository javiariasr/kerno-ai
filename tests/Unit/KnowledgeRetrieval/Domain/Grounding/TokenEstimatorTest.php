<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Grounding;

use App\KnowledgeRetrieval\Domain\Grounding\TokenEstimator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TokenEstimatorTest extends TestCase
{
    #[DataProvider('texts')]
    public function testEstimate(string $text, int $expected): void
    {
        self::assertSame($expected, TokenEstimator::estimate($text));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function texts(): iterable
    {
        yield 'vacío' => ['', 0];
        yield 'letras, con acentos' => ['cotización', 4];
        yield 'cada cifra y signo' => ['1.250,50', 8];
        yield 'bytes de otros caracteres' => ['€', 3];
        yield 'saltos y sangrías' => ["a\n\n    b", 4];
    }
}
