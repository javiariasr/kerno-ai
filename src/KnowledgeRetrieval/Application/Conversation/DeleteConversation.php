<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

final readonly class DeleteConversation implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $conversationId,
    ) {
    }
}
