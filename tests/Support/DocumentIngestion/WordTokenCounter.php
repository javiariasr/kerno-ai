<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

use App\DocumentIngestion\Domain\Chunking\TokenCounter;

/**
 * Un token por palabra (secuencia sin espacios, "|" incluido). Hace que los
 * cortes del chunker se puedan calcular a mano en los tests.
 */
final readonly class WordTokenCounter implements TokenCounter
{
    public function count(string $text): int
    {
        return \count(preg_split('/\s+/u', trim($text), -1, \PREG_SPLIT_NO_EMPTY) ?: []);
    }
}
