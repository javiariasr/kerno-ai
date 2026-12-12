<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Grounding;

use App\KnowledgeRetrieval\Domain\Conversation\Citation;

/**
 * Respuesta que se puede mostrar y guardar. Sin citas es siempre el rechazo
 * canónico, salvo si se cortó a mitad (CitationExtractorAndValidator::partial).
 */
final readonly class ValidatedAnswer
{
    /**
     * @param list<Citation> $citations      por número de cita
     * @param list<int>      $discarded      números citados que no existían
     * @param bool           $isReplaced     el modelo respondió algo sin ninguna cita válida
     */
    public function __construct(
        public string $content,
        public array $citations,
        public array $discarded = [],
        public bool $isReplaced = false,
    ) {
    }

    public function isRefusal(): bool
    {
        return [] === $this->citations;
    }
}
