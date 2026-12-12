<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Doctrine\Type;

use App\KnowledgeRetrieval\Domain\Conversation\MessageId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<MessageId>
 */
final class MessageIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return MessageId::class;
    }
}
