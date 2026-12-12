<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat\Stream;

final readonly class AnswerStarted implements ChatEvent
{
    public function __construct(
        public string $conversationId,
        public string $conversationTitle,
        public string $questionId,
        public string $answerId,
    ) {
    }
}
