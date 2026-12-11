<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Docling;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Extraction\DocumentElement;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Extraction\TableContent;

/**
 * Convierte un DoclingDocument (json_content de docling-serve) en
 * ExtractedDocument.
 *
 * - Orden de lectura: recorrido en preorden desde body. En DOCX el contenido
 *   cuelga como hijo de los encabezados, en PPTX de cada diapositiva.
 * - Solo la capa "body": cabeceras y pies de página quedan fuera.
 * - Niveles: title es el nivel 1 y section_header, su nivel + 1, para que un
 *   título del documento englobe sus secciones.
 * - XLSX: cada hoja (grupo "sheet") es una sección con el nombre de la hoja.
 * - PPTX: Docling no marca el título de la diapositiva; se toma como tal el
 *   primer texto corto de cada diapositiva (grupo "chapter"), y si no lo hay,
 *   "Diapositiva N".
 * - Tablas: celdas de la rejilla; las filas iniciales marcadas como
 *   column_header son la cabecera. Las leyendas referenciadas solo desde
 *   "captions" se añaden tras la tabla.
 *
 * Una estructura inesperada lanza \UnexpectedValueException.
 */
final class DoclingDocumentMapper
{
    private const int SLIDE_TITLE_MAX_LENGTH = 150;

    /** @var array<string, mixed> */
    private array $document = [];

    /** @var list<DocumentElement> */
    private array $elements = [];

    /** @var array<string, true> */
    private array $visited = [];

    private DocumentFormat $format = DocumentFormat::Pdf;

    private int $slides = 0;

    /**
     * @param array<mixed> $doclingDocument json_content de la respuesta
     */
    public function map(array $doclingDocument, DocumentFormat $format): ExtractedDocument
    {
        $this->document = self::map_($doclingDocument);
        $this->elements = [];
        $this->visited = [];
        $this->format = $format;
        $this->slides = 0;

        try {
            $this->walk(self::map_($this->document['body'] ?? null));
            $pages = \count(self::map_($this->document['pages'] ?? []));

            return new ExtractedDocument($this->elements, 0 === $pages ? null : $pages);
        } finally {
            $this->document = [];
            $this->elements = [];
            $this->visited = [];
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function walk(array $node): void
    {
        foreach (self::list($node['children'] ?? []) as $child) {
            $this->visit(self::string(self::map_($child)['$ref'] ?? null));
        }
    }

    private function visit(string $ref): void
    {
        if (isset($this->visited[$ref])) {
            return;
        }
        $this->visited[$ref] = true;

        [$collection, $item] = $this->resolve($ref);
        if ('body' !== ($item['content_layer'] ?? 'body')) {
            return;
        }

        match ($collection) {
            'groups' => $this->group($item),
            'texts' => $this->text($item),
            'tables' => $this->table($item),
            default => null,
        };

        $this->walk($item);
    }

    /**
     * @return array{string, array<string, mixed>}
     */
    private function resolve(string $ref): array
    {
        if (1 !== preg_match('~^#/([a-z_]+)/(\d+)$~D', $ref, $match)) {
            throw new \UnexpectedValueException(\sprintf('Referencia de Docling no válida: "%s".', $ref));
        }

        $items = self::list($this->document[$match[1]] ?? null);
        $index = (int) $match[2];
        if (!\array_key_exists($index, $items)) {
            throw new \UnexpectedValueException(\sprintf('La referencia "%s" no existe en el documento.', $ref));
        }

        return [$match[1], self::map_($items[$index])];
    }

    /**
     * @param array<string, mixed> $item
     */
    private function group(array $item): void
    {
        $label = $item['label'] ?? null;

        if ('sheet' === $label) {
            $name = trim(\is_string($item['name'] ?? null) ? $item['name'] : '');
            $this->elements[] = DocumentElement::heading('' === $name ? 'Hoja' : $name, 1, null);

            return;
        }

        if ('chapter' === $label && DocumentFormat::Pptx === $this->format) {
            $this->slideTitle($item);
        }
    }

    /**
     * @param array<string, mixed> $slide
     */
    private function slideTitle(array $slide): void
    {
        ++$this->slides;
        $title = 'Diapositiva '.$this->slides;
        $page = null;

        $first = self::list($slide['children'] ?? [])[0] ?? null;
        if (null !== $first) {
            $ref = self::string(self::map_($first)['$ref'] ?? null);
            [$collection, $item] = $this->resolve($ref);
            $text = trim(\is_string($item['text'] ?? null) ? $item['text'] : '');
            $page = self::page($item);

            if ('texts' === $collection && \in_array($item['label'] ?? null, ['title', 'section_header', 'text', 'paragraph'], true)
                && '' !== $text && mb_strlen($text) <= self::SLIDE_TITLE_MAX_LENGTH) {
                $title = $text;
                $this->visited[$ref] = true;
            }
        }

        $this->elements[] = DocumentElement::heading($title, 1, $page);
    }

    /**
     * @param array<string, mixed> $item
     */
    private function text(array $item): void
    {
        $text = trim(\is_string($item['text'] ?? null) ? $item['text'] : '');
        if ('' === $text) {
            return;
        }

        $page = self::page($item);
        $element = match ($item['label'] ?? null) {
            'title' => DocumentElement::heading($text, 1, $page),
            'section_header' => DocumentElement::heading($text, (\is_int($item['level'] ?? null) ? max(1, $item['level']) : 1) + 1, $page),
            'list_item' => DocumentElement::listItem($text, $page),
            'caption' => DocumentElement::caption($text, $page),
            'page_header', 'page_footer' => null,
            default => DocumentElement::paragraph($text, $page),
        };

        if (null !== $element) {
            $this->elements[] = $element;
        }
    }

    /**
     * @param array<string, mixed> $item
     */
    private function table(array $item): void
    {
        $rows = [];
        $headerRows = 0;
        $inHeader = true;

        foreach (self::list(self::map_(self::map_($item['data'] ?? null)['grid'] ?? [])) as $gridRow) {
            $cells = array_map(self::map_(...), self::list($gridRow));
            $texts = array_map(static fn (array $cell): string => trim(\is_string($cell['text'] ?? null) ? $cell['text'] : ''), $cells);
            if ([] === array_filter($texts, static fn (string $text): bool => '' !== $text)) {
                continue;
            }

            $isHeader = [] === array_filter($cells, static fn (array $cell): bool => true !== ($cell['column_header'] ?? false));
            if ($inHeader && $isHeader) {
                ++$headerRows;
            } else {
                $inHeader = false;
            }
            $rows[] = $texts;
        }

        // Una tabla con solo cabecera no aporta datos, pero sí texto.
        if ([] !== $rows) {
            $this->elements[] = DocumentElement::table(new TableContent($rows, min($headerRows, \count($rows))), self::page($item));
        }

        foreach (self::list($item['captions'] ?? []) as $caption) {
            $this->visit(self::string(self::map_($caption)['$ref'] ?? null));
        }
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function page(array $item): ?int
    {
        $prov = self::list($item['prov'] ?? []);
        if ([] === $prov) {
            return null;
        }
        $page = self::map_($prov[0])['page_no'] ?? null;

        return \is_int($page) && $page >= 1 ? $page : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function map_(mixed $value): array
    {
        if (!\is_array($value)) {
            throw new \UnexpectedValueException(\sprintf('Se esperaba un objeto JSON y se recibió %s.', get_debug_type($value)));
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException(\sprintf('Se esperaba una lista JSON y se recibió %s.', get_debug_type($value)));
        }

        return $value;
    }

    private static function string(mixed $value): string
    {
        if (!\is_string($value)) {
            throw new \UnexpectedValueException(\sprintf('Se esperaba texto y se recibió %s.', get_debug_type($value)));
        }

        return $value;
    }
}
