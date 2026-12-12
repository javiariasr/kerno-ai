<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Query;

/**
 * @implements Query<ConversationView>
 */
final readonly class GetConversation implements Query
{
    public function __construct(
        public SecurityContext $actor,
        public string $conversationId,
    ) {
    }
}
