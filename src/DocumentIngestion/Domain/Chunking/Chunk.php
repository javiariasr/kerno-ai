<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Chunking;

/**
 * Fragmento listo para vectorizar. content es el texto que se guarda, se
 * indexa por palabras y se cita; embeddingText es content con el contexto
 * del documento y la sección delante, y es lo que se envía al modelo.
 * pageStart y pageEnd son null si el formato no tiene páginas (DOCX).
 */
final readonly class Chunk
{
    public const string SECTION_SEPARATOR = ' › ';

    /**
     * @param list<string> $sectionPath encabezados, del más general al más concreto
     */
    public function __construct(
        public int $index,
        public string $content,
        public string $embeddingText,
        public int $tokenCount,
        public ?int $pageStart,
        public ?int $pageEnd,
        public array $sectionPath,
    ) {
    }

    public function sectionLabel(): ?string
    {
        return [] === $this->sectionPath ? null : implode(self::SECTION_SEPARATOR, $this->sectionPath);
    }
}
