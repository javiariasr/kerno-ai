<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat\Stream;

/**
 * Lo que ChatOrchestrator entrega a quien muestra la respuesta, en este
 * orden: AnswerStarted, SourcesFound, varios AnswerText o Heartbeat, y uno de
 * AnswerFinished, AnswerFailed o AnswerDiscarded.
 */
interface ChatEvent
{
}
