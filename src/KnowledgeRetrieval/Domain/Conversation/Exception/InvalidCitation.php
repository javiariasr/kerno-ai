<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation\Exception;

final class InvalidCitation extends \InvalidArgumentException
{
    public static function index(int $index): self
    {
        return new self(\sprintf('El número de una cita empieza en 1 y es %d.', $index));
    }

    public static function emptyField(string $field): self
    {
        return new self(\sprintf('A la cita le falta %s.', $field));
    }

    public static function contentHash(string $hash): self
    {
        return new self(\sprintf('"%s" no es un SHA-256 en hexadecimal.', $hash));
    }

    public static function generation(int $generation): self
    {
        return new self(\sprintf('La generación del documento empieza en 1 y es %d.', $generation));
    }
}
