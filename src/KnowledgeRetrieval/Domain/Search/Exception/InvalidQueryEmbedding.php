<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search\Exception;

final class InvalidQueryEmbedding extends \InvalidArgumentException
{
    public static function wrongDimensions(int $actual, int $expected): self
    {
        return new self(\sprintf('El vector de la pregunta tiene %d dimensiones y se esperaban %d.', $actual, $expected));
    }

    public static function notFinite(int $position): self
    {
        return new self(\sprintf('El valor %d del vector de la pregunta no es un número finito.', $position));
    }

    public static function zeroVector(): self
    {
        return new self('El vector de la pregunta es nulo (todos sus valores son 0).');
    }
}
