<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Doctrine\Type;

use App\KnowledgeRetrieval\Domain\Conversation\ConversationOwnerId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<ConversationOwnerId>
 */
final class ConversationOwnerIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return ConversationOwnerId::class;
    }
}
