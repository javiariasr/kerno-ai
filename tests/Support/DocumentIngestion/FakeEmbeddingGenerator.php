<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

use App\DocumentIngestion\Domain\Embedding\Embedding;
use App\DocumentIngestion\Domain\Embedding\EmbeddingGenerator;

/**
 * Vectores deterministas de 768 dimensiones derivados del texto, sin
 * Ollama. Puede programarse para fallar en las próximas llamadas.
 */
final class FakeEmbeddingGenerator implements EmbeddingGenerator
{
    public const string MODEL = 'fake-embed';
    public const int DIMENSIONS = 768;

    public int $calls = 0;

    /** @var list<list<string>> */
    public array $received = [];

    /** @var list<\Throwable> */
    private array $failures = [];

    public function failWith(\Throwable ...$failures): void
    {
        $this->failures = array_values($failures);
    }

    public function embedDocuments(array $texts): array
    {
        ++$this->calls;
        $failure = array_shift($this->failures);
        if (null !== $failure) {
            throw $failure;
        }
        $this->received[] = $texts;

        return array_map(static function (string $text): Embedding {
            $seed = crc32($text);
            $values = [];
            for ($i = 0; $i < self::DIMENSIONS; ++$i) {
                $values[] = (($seed + $i * 7919) % 1000) / 1000 + 0.001;
            }

            return new Embedding($values, self::DIMENSIONS);
        }, $texts);
    }

    public function model(): string
    {
        return self::MODEL;
    }

    public function dimensions(): int
    {
        return self::DIMENSIONS;
    }
}
