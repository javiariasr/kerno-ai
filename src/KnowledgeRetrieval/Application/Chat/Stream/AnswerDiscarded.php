<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat\Stream;

/**
 * La conversación se borró mientras se generaba la respuesta.
 */
final readonly class AnswerDiscarded implements ChatEvent
{
}
