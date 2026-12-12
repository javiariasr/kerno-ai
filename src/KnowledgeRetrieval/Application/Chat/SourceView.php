<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat;

use App\KnowledgeRetrieval\Domain\Conversation\Citation;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;

/**
 * Fuente que se muestra junto a la respuesta.
 */
final readonly class SourceView
{
    public const string DELETED_LABEL = 'documento eliminado';

    /**
     * @param string|null $documentId null si el documento ya no está disponible: no hay nada que enlazar
     * @param string|null $excerpt    null si el documento ya no está disponible
     * @param bool        $isStale    el último reproceso del documento falló y puede haber una versión más reciente
     */
    private function __construct(
        public int $index,
        public string $title,
        public ?string $location,
        public string $sourceType,
        public ?string $documentId,
        public ?string $excerpt,
        public bool $isStale,
    ) {
    }

    public static function found(int $index, RetrievedChunk $chunk): self
    {
        return new self($index, $chunk->documentTitle, $chunk->locationLabel(), $chunk->sourceType, $chunk->documentId->value, $chunk->content, $chunk->staleWarning);
    }

    public static function cited(Citation $citation, bool $isAvailable): self
    {
        return new self(
            $citation->index,
            $citation->documentTitle,
            $citation->locationLabel,
            $citation->sourceType,
            $isAvailable ? $citation->documentId->value : null,
            $isAvailable ? $citation->excerpt : null,
            false,
        );
    }

    public function isDeleted(): bool
    {
        return null === $this->documentId;
    }

    /**
     * Aviso que sustituye al extracto, o null si no hace falta ninguno.
     */
    public function notice(): ?string
    {
        return $this->isDeleted() ? self::DELETED_LABEL : null;
    }
}
