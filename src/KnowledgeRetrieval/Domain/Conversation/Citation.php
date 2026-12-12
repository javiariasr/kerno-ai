<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation;

use App\KnowledgeRetrieval\Domain\Conversation\Exception\InvalidCitation;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;
use App\KnowledgeRetrieval\Domain\Search\SourceDocumentId;

/**
 * Fuente de una respuesta, marcada en el texto como [index]. Es una copia de
 * lo que se leyó al responder: no cambia aunque después el documento se
 * renombre, se reprocese o se borre (D36). contentHash es el SHA-256 del
 * fragmento completo, aunque excerpt esté recortado.
 */
final readonly class Citation
{
    public const int EXCERPT_MAX_LENGTH = 4000;

    public string $excerpt;

    public function __construct(
        public int $index,
        public SourceDocumentId $documentId,
        public string $documentTitle,
        public string $sourceType,
        public ?string $externalId,
        public ?string $locationLabel,
        string $excerpt,
        public string $contentHash,
        public int $documentGeneration,
    ) {
        if ($index < 1) {
            throw InvalidCitation::index($index);
        }
        if ('' === trim($documentTitle)) {
            throw InvalidCitation::emptyField('el título del documento');
        }
        if ('' === trim($sourceType)) {
            throw InvalidCitation::emptyField('el origen del documento');
        }
        if ('' === trim($excerpt)) {
            throw InvalidCitation::emptyField('el extracto');
        }
        if (1 !== preg_match('/^[0-9a-f]{64}$/D', $contentHash)) {
            throw InvalidCitation::contentHash($contentHash);
        }
        if ($documentGeneration < 1) {
            throw InvalidCitation::generation($documentGeneration);
        }

        $this->excerpt = mb_strlen($excerpt) <= self::EXCERPT_MAX_LENGTH
            ? $excerpt
            : rtrim(mb_substr($excerpt, 0, self::EXCERPT_MAX_LENGTH - 1)).'…';
    }

    public static function fromChunk(int $index, RetrievedChunk $chunk): self
    {
        return new self(
            $index,
            $chunk->documentId,
            $chunk->documentTitle,
            $chunk->sourceType,
            $chunk->externalId,
            $chunk->locationLabel(),
            $chunk->content,
            $chunk->contentHash,
            $chunk->documentGeneration,
        );
    }
}
