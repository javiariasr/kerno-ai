<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Extraction;

/**
 * Resultado de la extracción, independiente de Docling.
 */
final readonly class ExtractedDocument
{
    /**
     * @param list<DocumentElement> $elements en orden de lectura
     * @param int|null              $pageCount null en formatos sin páginas
     */
    public function __construct(
        public array $elements,
        public ?int $pageCount,
    ) {
    }

    /**
     * Sin elementos de contenido (solo encabezados o nada) no hay fragmentos
     * que indexar: el documento falla con empty_content.
     */
    public function hasContent(): bool
    {
        foreach ($this->elements as $element) {
            if (ElementType::Heading !== $element->type) {
                return true;
            }
        }

        return false;
    }
}
