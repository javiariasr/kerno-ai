<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\KnowledgeRetrieval\Domain\Conversation\Conversation;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationId;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationOwnerId;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationRepository;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\ConversationNotFound;
use App\Shared\Domain\Exception\InvalidUuid;

/**
 * Cada conversación es solo de su dueño. ROLE_ADMIN no da acceso a las de
 * otros (D38).
 */
final readonly class ConversationAccess
{
    public function __construct(
        private ConversationRepository $conversations,
    ) {
    }

    /**
     * @throws ConversationNotFound
     */
    public function ownedBy(SecurityContext $actor, string $conversationId): Conversation
    {
        try {
            $id = new ConversationId($conversationId);
        } catch (InvalidUuid) {
            throw ConversationNotFound::withId($conversationId);
        }

        return $this->conversations->ofId($id, new ConversationOwnerId($actor->userId))
            ?? throw ConversationNotFound::withId($conversationId);
    }
}
