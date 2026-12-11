<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Extraction;

use App\DocumentIngestion\Domain\Extraction\Exception\InvalidDocumentElement;

/**
 * Un bloque del documento extraído, en orden de lectura. page es null en los
 * formatos sin paginación (DOCX).
 */
final readonly class DocumentElement
{
    private function __construct(
        public ElementType $type,
        public string $text,
        public ?int $page,
        public ?int $headingLevel = null,
        public ?TableContent $table = null,
    ) {
        if (null !== $page && $page < 1) {
            throw InvalidDocumentElement::invalidPage($page);
        }
    }

    /**
     * @param int $level 1 para el nivel superior
     */
    public static function heading(string $text, int $level, ?int $page): self
    {
        if ($level < 1) {
            throw InvalidDocumentElement::invalidHeadingLevel($level);
        }

        return new self(ElementType::Heading, self::requiredText($text), $page, $level);
    }

    public static function paragraph(string $text, ?int $page): self
    {
        return new self(ElementType::Paragraph, self::requiredText($text), $page);
    }

    public static function listItem(string $text, ?int $page): self
    {
        return new self(ElementType::ListItem, self::requiredText($text), $page);
    }

    public static function caption(string $text, ?int $page): self
    {
        return new self(ElementType::Caption, self::requiredText($text), $page);
    }

    public static function table(TableContent $table, ?int $page): self
    {
        return new self(ElementType::Table, '', $page, null, $table);
    }

    private static function requiredText(string $text): string
    {
        $text = trim($text);
        if ('' === $text) {
            throw InvalidDocumentElement::emptyText();
        }

        return $text;
    }
}
