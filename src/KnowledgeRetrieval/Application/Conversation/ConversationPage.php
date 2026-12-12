<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

final readonly class ConversationPage
{
    /**
     * @param list<ConversationSummary> $items de la más reciente a la más antigua
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    public function pageCount(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }
}
