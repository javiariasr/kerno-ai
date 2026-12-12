<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Doctrine\Type;

use App\KnowledgeRetrieval\Domain\Conversation\ConversationId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<ConversationId>
 */
final class ConversationIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return ConversationId::class;
    }
}
