<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Ha terminado una respuesta, con o sin éxito.
 */
final readonly class KnowledgeAnswered implements Event
{
    /** La conversación se borró mientras se generaba: no se ha guardado nada. */
    public const string DISCARDED = 'discarded';

    /**
     * @param string              $outcome          completed, refused, interrupted, failed o discarded
     * @param string|null         $model            null si no se llegó a llamar al modelo
     * @param int                 $citationCount    fuentes citadas, aunque varias sean del mismo documento
     * @param list<CitedDocument> $citedDocuments   uno por documento
     * @param int                 $invalidCitations citas a fuentes que no existían, eliminadas del texto
     * @param int|null            $retrievalMs      null si la respuesta se descartó antes de guardar la búsqueda
     * @param string|null         $failure          motivo, si outcome es failed
     */
    public function __construct(
        public SecurityContext $actor,
        public string $conversationId,
        public string $messageId,
        public string $outcome,
        public ?string $model,
        public int $citationCount,
        public array $citedDocuments,
        public int $invalidCitations,
        public ?int $retrievalMs,
        public ?int $generationMs,
        public ?int $promptTokens,
        public ?int $answerTokens,
        public ?string $failure,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
