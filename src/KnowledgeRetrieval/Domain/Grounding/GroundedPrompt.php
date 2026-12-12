<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Grounding;

use App\KnowledgeRetrieval\Domain\Completion\PromptMessage;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;

/**
 * Mensajes para el modelo y las fuentes que contienen, con el número con el
 * que puede citarlas.
 */
final readonly class GroundedPrompt
{
    /**
     * @param non-empty-list<PromptMessage>       $messages
     * @param non-empty-array<int, RetrievedChunk> $sources  por número de cita, desde 1
     */
    public function __construct(
        public array $messages,
        public array $sources,
        public int $estimatedTokens,
    ) {
    }
}
