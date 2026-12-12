<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat\Stream;

use App\KnowledgeRetrieval\Application\Chat\SourceView;
use App\KnowledgeRetrieval\Domain\Completion\ChatFailure;

/**
 * El modelo no ha respondido. Las fuentes siguen siendo válidas y se puede
 * repetir la pregunta.
 */
final readonly class AnswerFailed implements ChatEvent
{
    /**
     * @param list<SourceView> $sources
     */
    public function __construct(
        public ChatFailure $reason,
        public array $sources,
    ) {
    }
}
