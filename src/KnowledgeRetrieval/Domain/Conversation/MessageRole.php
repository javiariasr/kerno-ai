<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation;

enum MessageRole: string
{
    case User = 'user';
    case Assistant = 'assistant';
}
