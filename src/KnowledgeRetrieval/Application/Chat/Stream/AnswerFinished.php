<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat\Stream;

use App\KnowledgeRetrieval\Application\Chat\SourceView;
use App\KnowledgeRetrieval\Domain\Conversation\MessageStatus;

final readonly class AnswerFinished implements ChatEvent
{
    /**
     * @param MessageStatus    $status      completed, refused o interrupted
     * @param string           $html        contenido definitivo y saneado
     * @param list<SourceView> $citations   las citadas en el texto
     * @param bool             $isTruncated el modelo llegó a su máximo de tokens
     */
    public function __construct(
        public MessageStatus $status,
        public string $html,
        public array $citations,
        public bool $isTruncated = false,
    ) {
    }
}
