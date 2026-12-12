<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation;

/**
 * Estado de un mensaje. Las preguntas nacen completed; las respuestas nacen
 * streaming y acaban en uno de los otros cuatro estados, todos finales:
 *
 *   completed    respuesta con al menos una cita válida
 *   refused      sin información suficiente para responder
 *   interrupted  cortada a mitad (cancelada o con la conexión perdida)
 *   failed       el modelo no llegó a responder
 */
enum MessageStatus: string
{
    case Streaming = 'streaming';
    case Completed = 'completed';
    case Refused = 'refused';
    case Interrupted = 'interrupted';
    case Failed = 'failed';

    public function canTransitionTo(self $target): bool
    {
        return self::Streaming === $this && self::Streaming !== $target;
    }

    public function isFinal(): bool
    {
        return self::Streaming !== $this;
    }
}
