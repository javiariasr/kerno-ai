<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

use App\DocumentIngestion\Domain\Extraction\DocumentElement;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Extraction\TableContent;

/**
 * Convierte las respuestas grabadas de Docling (tests/Fixtures/Docling) en
 * ExtractedDocument para probar el chunker con documentos reales.
 *
 * Provisional: en el paso 4 del Hito 2 lo sustituye el mapper de
 * Infrastructure (DoclingDocumentMapper), que tendrá sus propios tests, y
 * este lector se elimina.
 */
final class DoclingFixture
{
    private const string DIRECTORY = __DIR__.'/../../Fixtures/Docling';

    /** @var array<string, mixed> */
    private array $document;

    /** @var list<DocumentElement> */
    private array $elements = [];

    private function __construct(string $name)
    {
        $contents = file_get_contents(self::DIRECTORY.'/'.$name.'.result.json');
        \assert(\is_string($contents));
        $response = self::map(json_decode($contents, true, flags: \JSON_THROW_ON_ERROR));
        $this->document = self::map(self::map($response['document'])['json_content']);
    }

    public static function extracted(string $name): ExtractedDocument
    {
        $fixture = new self($name);
        $fixture->walk(self::map($fixture->document['body']));
        $pages = \count(self::map($fixture->document['pages'] ?? []));

        return new ExtractedDocument($fixture->elements, 0 === $pages ? null : $pages);
    }

    /**
     * Recorrido en preorden desde body: en DOCX el contenido cuelga como
     * hijo de los encabezados.
     *
     * @param array<string, mixed> $node
     */
    private function walk(array $node): void
    {
        foreach (self::list($node['children'] ?? []) as $child) {
            $ref = self::string(self::map($child)['$ref']);
            [, $collection, $index] = explode('/', $ref);
            $item = self::map(self::list($this->document[$collection])[(int) $index]);

            if ('body' !== ($item['content_layer'] ?? 'body')) {
                continue;
            }

            match ($collection) {
                'groups' => $this->group($item),
                'texts' => $this->text($item),
                'tables' => $this->table($item),
                default => null,
            };

            $this->walk($item);
        }
    }

    /**
     * @param array<string, mixed> $item
     */
    private function group(array $item): void
    {
        // Cada hoja de un XLSX es una sección con el nombre de la hoja.
        if ('sheet' === $item['label']) {
            $this->elements[] = DocumentElement::heading(self::string($item['name']), 1, null);
        }
    }

    /**
     * @param array<string, mixed> $item
     */
    private function text(array $item): void
    {
        $text = trim(self::string($item['text']));
        if ('' === $text) {
            return;
        }

        $page = self::page($item);
        $element = match (self::string($item['label'])) {
            'title' => DocumentElement::heading($text, 1, $page),
            'section_header' => DocumentElement::heading($text, \is_int($item['level'] ?? null) ? $item['level'] : 1, $page),
            'list_item' => DocumentElement::listItem($text, $page),
            'caption' => DocumentElement::caption($text, $page),
            'page_header', 'page_footer', 'footnote' => null,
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
        foreach (self::list(self::map($item['data'])['grid']) as $gridRow) {
            $cells = array_map(self::map(...), self::list($gridRow));
            $rows[] = array_map(static fn (array $cell): string => self::string($cell['text']), $cells);

            $isHeader = [] !== $cells && [] === array_filter($cells, static fn (array $cell): bool => true !== $cell['column_header']);
            if ($inHeader && $isHeader) {
                ++$headerRows;
            } else {
                $inHeader = false;
            }
        }

        if ([] !== $rows) {
            $this->elements[] = DocumentElement::table(new TableContent($rows, $headerRows), self::page($item));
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
        $page = self::map($prov[0])['page_no'];

        return \is_int($page) ? $page : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        \assert(\is_array($value));

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        \assert(\is_array($value) && array_is_list($value));

        return $value;
    }

    private static function string(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }
}
