<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Markdown;

use League\CommonMark\Node\Inline\AbstractInline;

final class CitationReference extends AbstractInline
{
    public function __construct(
        public readonly int $number,
    ) {
        parent::__construct();
    }
}
