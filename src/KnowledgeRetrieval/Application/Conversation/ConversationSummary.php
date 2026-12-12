<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

final readonly class ConversationSummary
{
    public function __construct(
        public string $id,
        public string $title,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }
}
