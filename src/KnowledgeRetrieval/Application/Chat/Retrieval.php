<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat;

use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;

final readonly class Retrieval
{
    /**
     * @param list<RetrievedChunk> $chunks
     */
    public function __construct(
        public array $chunks,
        public bool $lexicalOnly,
        public int $durationMs,
    ) {
    }
}
