<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Sin el título: es el principio de una pregunta que el usuario ha pedido
 * borrar.
 */
final readonly class ConversationDeleted implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $conversationId,
        public int $messageCount,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
