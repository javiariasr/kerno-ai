<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat\Stream;

/**
 * Texto del modelo según llega, sin validar: hay que mostrarlo como texto
 * plano, nunca como HTML, y sustituirlo por el de AnswerFinished.
 */
final readonly class AnswerText implements ChatEvent
{
    public function __construct(
        public string $text,
    ) {
    }
}
