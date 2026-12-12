<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Completion;

/**
 * Datos finales de una generación, según el modelo.
 */
final readonly class CompletionMetrics
{
    /**
     * @param bool $truncated la respuesta llegó al máximo de tokens y está cortada
     */
    public function __construct(
        public int $promptTokens,
        public int $answerTokens,
        public int $durationMs,
        public bool $truncated,
    ) {
    }
}
