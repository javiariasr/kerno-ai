<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

final readonly class ConversationView
{
    /**
     * @param list<MessageView> $messages          del más antiguo al más reciente
     * @param bool              $hasEarlierMessages hay más mensajes, anteriores a estos
     */
    public function __construct(
        public string $id,
        public string $title,
        public array $messages,
        public bool $hasEarlierMessages,
    ) {
    }
}
