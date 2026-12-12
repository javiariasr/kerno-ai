<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search\Exception;

final class InvalidSearchQuery extends \InvalidArgumentException
{
    public static function notUtf8(): self
    {
        return new self('La pregunta no es texto UTF-8 válido.');
    }

    public static function empty(): self
    {
        return new self('La pregunta está vacía.');
    }

    public static function tooLong(int $length, int $max): self
    {
        return new self(\sprintf('La pregunta tiene %d caracteres y el máximo es %d.', $length, $max));
    }

    public static function limit(int $limit, int $max): self
    {
        return new self(\sprintf('El límite de resultados debe estar entre 1 y %d y es %d.', $max, $limit));
    }
}
