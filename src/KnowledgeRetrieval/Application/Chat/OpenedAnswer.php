<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\KnowledgeRetrieval\Domain\Conversation\Message;

/**
 * Pregunta ya guardada, con su respuesta en curso.
 *
 * @internal
 */
final readonly class OpenedAnswer
{
    public function __construct(
        public SecurityContext $actor,
        public string $question,
        public string $conversationTitle,
        public string $questionId,
        public Message $message,
        public ChatHistory $history,
    ) {
    }

    public function conversationId(): string
    {
        return $this->message->conversationId()->value;
    }
}
