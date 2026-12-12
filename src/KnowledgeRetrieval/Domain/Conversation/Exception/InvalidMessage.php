<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation\Exception;

final class InvalidMessage extends \DomainException
{
    public static function emptyContent(): self
    {
        return new self('El mensaje no tiene texto.');
    }

    public static function withoutCitations(): self
    {
        return new self('Una respuesta completa necesita al menos una cita: sin ninguna, es un rechazo.');
    }

    public static function withoutSources(): self
    {
        return new self('Una respuesta con texto generado necesita los departamentos de sus fuentes.');
    }

    public static function duplicatedCitation(int $index): self
    {
        return new self(\sprintf('La cita [%d] está repetida.', $index));
    }

    public static function negativeDuration(int $milliseconds): self
    {
        return new self(\sprintf('La duración no puede ser negativa y es %d ms.', $milliseconds));
    }
}
