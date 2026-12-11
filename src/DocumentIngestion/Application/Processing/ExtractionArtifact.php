<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Processing;

use App\DocumentIngestion\Domain\Extraction\DocumentElement;
use App\DocumentIngestion\Domain\Extraction\ElementType;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Extraction\TableContent;

/**
 * extraction.json: el resultado de la extracción de una generación del
 * documento. Si falla Ollama, el reintento lo reutiliza y no vuelve a llamar
 * a Docling. Un reprocesado cambia la generación y vuelve a extraer.
 */
final class ExtractionArtifact
{
    public const string NAME = 'extraction.json';
    private const int SCHEMA = 1;

    public static function encode(ExtractedDocument $document, int $generation): string
    {
        $elements = array_map(static fn (DocumentElement $element): array => array_filter([
            'type' => $element->type->value,
            'text' => $element->text,
            'page' => $element->page,
            'level' => $element->headingLevel,
            'rows' => $element->table?->rows,
            'header_rows' => $element->table?->headerRowCount,
        ], static fn (mixed $value): bool => null !== $value), $document->elements);

        return json_encode([
            'schema' => self::SCHEMA,
            'generation' => $generation,
            'page_count' => $document->pageCount,
            'elements' => $elements,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * null si el artefacto es de otra generación o no se puede leer: en ese
     * caso se vuelve a extraer.
     */
    public static function decode(string $json, int $generation): ?ExtractedDocument
    {
        try {
            $data = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
            if (!\is_array($data) || self::SCHEMA !== ($data['schema'] ?? null) || $generation !== ($data['generation'] ?? null)) {
                return null;
            }

            $pageCount = $data['page_count'] ?? null;
            $elements = [];
            foreach (\is_array($data['elements'] ?? null) ? $data['elements'] : [] as $item) {
                $elements[] = self::element(\is_array($item) ? $item : []);
            }

            return new ExtractedDocument($elements, \is_int($pageCount) ? $pageCount : null);
        } catch (\JsonException|\InvalidArgumentException|\ValueError|\TypeError) {
            return null;
        }
    }

    /**
     * @param array<mixed> $item
     */
    private static function element(array $item): DocumentElement
    {
        $text = \is_string($item['text'] ?? null) ? $item['text'] : '';
        $page = \is_int($item['page'] ?? null) ? $item['page'] : null;

        return match (ElementType::from(\is_string($item['type'] ?? null) ? $item['type'] : '')) {
            ElementType::Heading => DocumentElement::heading($text, \is_int($item['level'] ?? null) ? $item['level'] : 0, $page),
            ElementType::Paragraph => DocumentElement::paragraph($text, $page),
            ElementType::ListItem => DocumentElement::listItem($text, $page),
            ElementType::Caption => DocumentElement::caption($text, $page),
            ElementType::Table => DocumentElement::table(self::table($item), $page),
        };
    }

    /**
     * @param array<mixed> $item
     */
    private static function table(array $item): TableContent
    {
        $rows = [];
        foreach (\is_array($item['rows'] ?? null) ? $item['rows'] : [] as $row) {
            if (!\is_array($row)) {
                throw new \InvalidArgumentException('Fila de tabla no válida.');
            }
            $rows[] = array_values(array_map(static fn (mixed $cell): string => \is_string($cell) ? $cell : throw new \InvalidArgumentException('Celda no válida.'), $row));
        }

        return new TableContent($rows, \is_int($item['header_rows'] ?? null) ? $item['header_rows'] : 0);
    }
}
