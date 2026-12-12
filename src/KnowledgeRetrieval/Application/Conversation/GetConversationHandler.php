<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

use App\KnowledgeRetrieval\Application\Chat\AnswerRenderer;
use App\KnowledgeRetrieval\Application\Chat\SourceView;
use App\KnowledgeRetrieval\Domain\Conversation\ChunkCitationReader;
use App\KnowledgeRetrieval\Domain\Conversation\Citation;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationOwnerId;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationRepository;
use App\KnowledgeRetrieval\Domain\Conversation\Message;
use App\KnowledgeRetrieval\Domain\Conversation\MessageRole;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use App\KnowledgeRetrieval\Domain\Search\SourceDocumentId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetConversationHandler
{
    private const int MAX_MESSAGES = 200;

    public function __construct(
        private ConversationAccess $access,
        private ConversationRepository $conversations,
        private ChunkCitationReader $citations,
        private AnswerRenderer $renderer,
    ) {
    }

    public function __invoke(GetConversation $query): ConversationView
    {
        $conversation = $this->access->ownedBy($query->actor, $query->conversationId);
        $messages = $this->conversations->lastMessages($conversation->id(), new ConversationOwnerId($query->actor->userId), self::MAX_MESSAGES + 1);
        $hasEarlier = \count($messages) > self::MAX_MESSAGES;
        $messages = \array_slice($messages, -self::MAX_MESSAGES);

        $departments = array_map(static fn (string $id): SourceDepartmentId => new SourceDepartmentId($id), $query->actor->authorizedDepartmentIds());
        $available = $this->availableDocuments($messages, $departments);

        return new ConversationView(
            $conversation->id()->value,
            $conversation->title(),
            array_map(fn (Message $message): MessageView => match (true) {
                MessageRole::User === $message->role() => MessageView::question($message),
                !$message->isVisibleWith($departments) => MessageView::hidden($message),
                default => MessageView::answer(
                    $message,
                    $this->renderer->toHtml($message->content()),
                    array_map(
                        static fn (Citation $citation): SourceView => SourceView::cited($citation, isset($available[$citation->documentId->value])),
                        $message->citations(),
                    ),
                ),
            }, $messages),
            $hasEarlier,
        );
    }

    /**
     * @param list<Message>            $messages
     * @param list<SourceDepartmentId> $departments
     *
     * @return array<string, true>
     */
    private function availableDocuments(array $messages, array $departments): array
    {
        $cited = [];
        foreach ($messages as $message) {
            foreach ($message->citations() as $citation) {
                $cited[$citation->documentId->value] = $citation->documentId;
            }
        }

        return array_fill_keys(
            array_map(static fn (SourceDocumentId $id): string => $id->value, $this->citations->stillAvailable(array_values($cited), $departments)),
            true,
        );
    }
}
