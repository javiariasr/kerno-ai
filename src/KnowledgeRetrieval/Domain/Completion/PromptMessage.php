<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Completion;

final readonly class PromptMessage
{
    public function __construct(
        public PromptRole $role,
        public string $content,
    ) {
    }
}
