<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

use App\KnowledgeRetrieval\Application\Event\ConversationDeleted;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationRepository;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Borrado físico, también si hay una respuesta en curso: ChatOrchestrator la
 * descarta al terminar.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeleteConversationHandler
{
    public function __construct(
        private ConversationAccess $access,
        private ConversationRepository $conversations,
        private EventBus $events,
        private Clock $clock,
    ) {
    }

    public function __invoke(DeleteConversation $command): void
    {
        $conversation = $this->access->ownedBy($command->actor, $command->conversationId);
        $messageCount = $this->conversations->countMessages($conversation->id());
        $this->conversations->delete($conversation);

        $this->events->publish(new ConversationDeleted($command->actor, $conversation->id()->value, $messageCount, $this->clock->now()));
    }
}
