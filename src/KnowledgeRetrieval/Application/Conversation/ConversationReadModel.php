<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

use App\IdentityAccess\Application\Security\SecurityContext;

interface ConversationReadModel
{
    /**
     * Conversaciones del propio usuario, nunca de otros.
     */
    public function list(SecurityContext $actor, int $page, int $perPage, string $search = ''): ConversationPage;
}
