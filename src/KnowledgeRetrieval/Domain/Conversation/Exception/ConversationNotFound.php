<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation\Exception;

/**
 * No existe o es de otro usuario: el mensaje no distingue los dos casos, para
 * no confirmar que existe.
 */
final class ConversationNotFound extends \RuntimeException
{
    public static function withId(string $id): self
    {
        return new self(\sprintf('La conversación "%s" no existe.', $id));
    }
}
