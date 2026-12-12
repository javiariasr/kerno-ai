<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Doctrine\Record;

use App\KnowledgeRetrieval\Domain\Conversation\Citation;
use App\KnowledgeRetrieval\Domain\Conversation\MessageId;
use App\KnowledgeRetrieval\Domain\Search\SourceDocumentId;

/**
 * Fila de chat_citations. Citation es un Value Object sin identidad ni
 * referencia a su mensaje, y Doctrine necesita las dos.
 */
final readonly class CitationRecord
{
    private function __construct(
        private MessageId $messageId,
        private int $index,
        private SourceDocumentId $documentId,
        private string $documentTitle,
        private string $sourceType,
        private ?string $externalId,
        private ?string $locationLabel,
        private string $excerpt,
        private string $contentHash,
        private int $documentGeneration,
    ) {
    }

    public static function of(MessageId $messageId, Citation $citation): self
    {
        return new self(
            $messageId,
            $citation->index,
            $citation->documentId,
            $citation->documentTitle,
            $citation->sourceType,
            $citation->externalId,
            $citation->locationLabel,
            $citation->excerpt,
            $citation->contentHash,
            $citation->documentGeneration,
        );
    }

    public function messageId(): MessageId
    {
        return $this->messageId;
    }

    public function toCitation(): Citation
    {
        return new Citation(
            $this->index,
            $this->documentId,
            $this->documentTitle,
            $this->sourceType,
            $this->externalId,
            $this->locationLabel,
            $this->excerpt,
            $this->contentHash,
            $this->documentGeneration,
        );
    }
}
