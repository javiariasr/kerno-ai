<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Chunking\Exception;

final class InvalidChunkingPolicy extends \InvalidArgumentException
{
    public static function sizes(int $targetTokens, int $maxTokens): self
    {
        return new self(\sprintf('Tamaños de fragmento no válidos: objetivo %d y máximo %d (el objetivo debe ser al menos 1 y no superar el máximo).', $targetTokens, $maxTokens));
    }

    public static function overlap(float $ratio): self
    {
        return new self(\sprintf('Solapamiento no válido: %s (debe estar entre 0 y 0,5, sin incluir 0,5).', $ratio));
    }
}
