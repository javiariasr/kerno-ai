<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search\Exception;

final class InvalidRelevancePolicy extends \InvalidArgumentException
{
    public static function threshold(float $threshold): self
    {
        return new self(\sprintf('El umbral de similitud debe ser mayor que 0 y como máximo 1, y es %s.', $threshold));
    }
}
