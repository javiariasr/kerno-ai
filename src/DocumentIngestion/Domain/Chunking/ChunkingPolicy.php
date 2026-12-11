<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Chunking;

use App\DocumentIngestion\Domain\Chunking\Exception\InvalidChunkingPolicy;

/**
 * Tamaños del troceado (decisión D5): se acumulan bloques hasta llegar a
 * targetTokens, sin pasar nunca de maxTokens, y cada fragmento empieza con
 * el final del anterior de la misma sección (overlapRatio de targetTokens).
 */
final readonly class ChunkingPolicy
{
    public function __construct(
        public int $targetTokens,
        public int $maxTokens,
        public float $overlapRatio,
    ) {
        if ($targetTokens < 1 || $maxTokens < $targetTokens) {
            throw InvalidChunkingPolicy::sizes($targetTokens, $maxTokens);
        }
        if ($overlapRatio < 0.0 || $overlapRatio >= 0.5) {
            throw InvalidChunkingPolicy::overlap($overlapRatio);
        }
    }

    public static function default(): self
    {
        return new self(650, 800, 0.12);
    }

    public function overlapTokens(): int
    {
        return (int) floor($this->targetTokens * $this->overlapRatio);
    }
}
