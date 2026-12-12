<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListConversationsHandler
{
    public function __construct(
        private ConversationReadModel $conversations,
    ) {
    }

    public function __invoke(ListConversations $query): ConversationPage
    {
        return $this->conversations->list($query->actor, $query->page, $query->perPage, $query->search);
    }
}
