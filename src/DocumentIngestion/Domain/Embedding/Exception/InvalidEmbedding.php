<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Embedding\Exception;

final class InvalidEmbedding extends \InvalidArgumentException
{
    public static function wrongDimensions(int $actual, int $expected): self
    {
        return new self(\sprintf('El vector tiene %d dimensiones y se esperaban %d.', $actual, $expected));
    }

    public static function notFinite(int $position): self
    {
        return new self(\sprintf('El valor %d del vector no es un número finito.', $position));
    }

    public static function zeroVector(): self
    {
        return new self('El vector es nulo (todos sus valores son 0).');
    }
}
