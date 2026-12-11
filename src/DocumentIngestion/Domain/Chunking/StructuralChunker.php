<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Chunking;

use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Extraction\DocumentElement;
use App\DocumentIngestion\Domain\Extraction\ElementType;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Extraction\TableContent;

/**
 * Trocea un documento extraído respetando su estructura (decisión D5):
 *
 * - Un fragmento nunca mezcla secciones: los encabezados forman la ruta de
 *   sección (sectionPath) y cada sección se trocea por separado.
 * - Dentro de la sección se acumulan bloques hasta ChunkingPolicy::targetTokens
 *   sin pasar de maxTokens. Un párrafo más largo que maxTokens se parte por
 *   frases y, si una frase sigue siendo demasiado larga, por palabras.
 * - Una tabla nunca se corta a mitad de fila. Si no cabe, se parte en grupos
 *   de filas y cada grupo repite la cabecera.
 * - Cada fragmento empieza con el final del anterior de la misma sección:
 *   frases completas, de uno o varios bloques, hasta overlapTokens. No se
 *   solapan filas de tabla.
 *
 * Los encabezados no se repiten en content: viajan en sectionPath y en el
 * contexto de embeddingText.
 */
final readonly class StructuralChunker
{
    public function __construct(
        private TokenCounter $tokens,
        private ChunkingPolicy $policy,
    ) {
    }

    /**
     * @return list<Chunk>
     */
    public function chunk(ExtractedDocument $document, FileName $fileName): array
    {
        $chunks = [];
        foreach ($this->sections($document) as [$path, $elements]) {
            $blocks = [];
            foreach ($elements as $element) {
                array_push($blocks, ...$this->blocksFor($element));
            }

            foreach ($this->pack($blocks) as $group) {
                $chunks[] = $this->buildChunk(\count($chunks), $group, $path, $fileName);
            }
        }

        return $chunks;
    }

    /**
     * Elementos de contenido agrupados por ruta de sección, en orden. Una
     * sección sin contenido (un encabezado seguido de otro) no aparece.
     *
     * @return list<array{list<string>, non-empty-list<DocumentElement>}>
     */
    private function sections(ExtractedDocument $document): array
    {
        $sections = [];
        /** @var list<array{int, string}> $headings */
        $headings = [];
        $elements = [];

        foreach ($document->elements as $element) {
            if (ElementType::Heading !== $element->type) {
                $elements[] = $element;

                continue;
            }

            if ([] !== $elements) {
                $sections[] = [self::path($headings), $elements];
                $elements = [];
            }

            $level = $element->headingLevel ?? 1;
            while ([] !== $headings && $headings[\count($headings) - 1][0] >= $level) {
                array_pop($headings);
            }
            $headings[] = [$level, $element->text];
        }

        if ([] !== $elements) {
            $sections[] = [self::path($headings), $elements];
        }

        return $sections;
    }

    /**
     * @param list<array{int, string}> $headings
     *
     * @return list<string>
     */
    private static function path(array $headings): array
    {
        return array_map(static fn (array $heading): string => $heading[1], $headings);
    }

    /**
     * @return list<ChunkBlock>
     */
    private function blocksFor(DocumentElement $element): array
    {
        if (ElementType::Table === $element->type && null !== $element->table) {
            return $this->tableBlocks($element->table, $element->page);
        }

        $text = ElementType::ListItem === $element->type ? '- '.$element->text : $element->text;
        $tokens = $this->tokens->count($text);
        if ($tokens <= $this->policy->maxTokens) {
            return [new ChunkBlock($text, $tokens, $element->page)];
        }

        return array_map(
            fn (string $piece): ChunkBlock => new ChunkBlock($piece, $this->tokens->count($piece), $element->page),
            $this->splitText($text, $this->policy->maxTokens),
        );
    }

    /**
     * La tabla entera si cabe en maxTokens; si no, grupos de filas que
     * repiten la cabecera. Una fila que por sí sola no cabe va en su propio
     * grupo aunque lo supere: nunca se parte una fila.
     *
     * @return list<ChunkBlock>
     */
    private function tableBlocks(TableContent $table, ?int $page): array
    {
        $columns = $table->columnCount();
        $headerLines = self::headerLines($table->headerRows(), $columns);
        $headerTokens = $this->tokens->count(implode("\n", $headerLines));

        $bodyLines = [];
        $bodyTokens = 0;
        foreach ($table->bodyRows() as $row) {
            $line = self::tableLine($row, $columns);
            $bodyLines[] = [$line, $this->tokens->count($line)];
            $bodyTokens += $bodyLines[\count($bodyLines) - 1][1];
        }

        if ($headerTokens + $bodyTokens <= $this->policy->maxTokens) {
            return [self::tableBlock($headerLines, array_column($bodyLines, 0), $headerTokens + $bodyTokens, $page)];
        }

        $blocks = [];
        $group = [];
        $groupTokens = $headerTokens;
        foreach ($bodyLines as [$line, $tokens]) {
            if ([] !== $group && $groupTokens + $tokens > $this->policy->maxTokens) {
                $blocks[] = self::tableBlock($headerLines, $group, $groupTokens, $page);
                $group = [];
                $groupTokens = $headerTokens;
            }
            $group[] = $line;
            $groupTokens += $tokens;
        }
        if ([] !== $group) {
            $blocks[] = self::tableBlock($headerLines, $group, $groupTokens, $page);
        }

        return $blocks;
    }

    /**
     * @param list<string> $headerLines
     * @param list<string> $bodyLines
     */
    private static function tableBlock(array $headerLines, array $bodyLines, int $tokens, ?int $page): ChunkBlock
    {
        return new ChunkBlock(implode("\n", [...$headerLines, ...$bodyLines]), $tokens, $page, isTable: true);
    }

    /**
     * Filas de cabecera en Markdown seguidas de la línea separadora. Sin
     * cabecera no hay separador: las filas se escriben igual, con "|".
     *
     * @param list<list<string>> $rows
     *
     * @return list<string>
     */
    private static function headerLines(array $rows, int $columns): array
    {
        if ([] === $rows) {
            return [];
        }

        $lines = array_map(static fn (array $row): string => self::tableLine($row, $columns), $rows);
        $lines[] = '|'.str_repeat(' --- |', $columns);

        return $lines;
    }

    /**
     * @param list<string> $cells
     */
    private static function tableLine(array $cells, int $columns): string
    {
        $cells = array_pad($cells, $columns, '');
        $cells = array_map(
            static fn (string $cell): string => str_replace('|', '\|', trim(preg_replace('/\s+/u', ' ', $cell) ?? '')),
            $cells,
        );

        return '| '.implode(' | ', $cells).' |';
    }

    /**
     * Agrupa los bloques de una sección en fragmentos y añade el solapamiento.
     *
     * @param list<ChunkBlock> $blocks
     *
     * @return list<non-empty-list<ChunkBlock>>
     */
    private function pack(array $blocks): array
    {
        $groups = [];
        $current = [];
        $currentTokens = 0;
        $hasNewContent = false;

        foreach ($blocks as $block) {
            if ($hasNewContent && ($currentTokens >= $this->policy->targetTokens || $currentTokens + $block->tokens > $this->policy->maxTokens)) {
                $groups[] = $current;
                $overlap = $this->overlapAfter($current);

                $current = [];
                $currentTokens = 0;
                // El solapamiento cede si con él el bloque siguiente no cabría.
                if (null !== $overlap && $overlap->tokens + $block->tokens <= $this->policy->maxTokens) {
                    $current[] = $overlap;
                    $currentTokens = $overlap->tokens;
                }
                $hasNewContent = false;
            }

            $current[] = $block;
            $currentTokens += $block->tokens;
            $hasNewContent = true;
        }

        if ($hasNewContent) {
            $groups[] = $current;
        }

        return $groups;
    }

    /**
     * Final del fragmento anterior que se repite al principio del siguiente:
     * frases completas, empezando por el final y retrocediendo por los
     * bloques (sin cruzar una tabla), mientras quepan en overlapTokens. Si ni
     * la última frase cabe, sus últimas palabras.
     *
     * @param non-empty-list<ChunkBlock> $group
     */
    private function overlapAfter(array $group): ?ChunkBlock
    {
        $limit = $this->policy->overlapTokens();
        $last = $group[\count($group) - 1];
        if (0 === $limit || $last->isTable) {
            return null;
        }

        /** @var list<string> $parts */
        $parts = [];
        $used = 0;
        $page = $last->page;
        foreach (array_reverse($group) as $block) {
            if ($block->isTable) {
                break;
            }

            $sentences = self::sentences($block->text);
            $taken = [];
            foreach (array_reverse($sentences) as $sentence) {
                if ($used + $this->tokens->count(implode(' ', [$sentence, ...$taken])) > $limit) {
                    break;
                }
                array_unshift($taken, $sentence);
            }

            if ([] !== $taken) {
                $text = implode(' ', $taken);
                array_unshift($parts, $text);
                $used += $this->tokens->count($text);
                $page = $block->page ?? $page;
            }
            if (\count($taken) < \count($sentences)) {
                break;
            }
        }

        if ([] === $parts) {
            $taken = [];
            foreach (array_reverse(self::words($last->text)) as $word) {
                if ($this->tokens->count(implode(' ', [$word, ...$taken])) > $limit) {
                    break;
                }
                array_unshift($taken, $word);
            }
            if ([] === $taken) {
                return null;
            }
            $parts = [implode(' ', $taken)];
        }

        $text = implode("\n\n", $parts);

        return new ChunkBlock($text, $this->tokens->count($text), $page, isOverlap: true);
    }

    /**
     * Parte un texto que no cabe en un fragmento: por frases y, dentro de una
     * frase demasiado larga, por palabras.
     *
     * @return list<string>
     */
    private function splitText(string $text, int $limit): array
    {
        $pieces = [];
        $current = '';
        foreach (self::sentences($text) as $sentence) {
            $units = $this->tokens->count($sentence) <= $limit ? [$sentence] : self::words($sentence);
            foreach ($units as $unit) {
                $candidate = '' === $current ? $unit : $current.' '.$unit;
                if ('' !== $current && $this->tokens->count($candidate) > $limit) {
                    $pieces[] = $current;
                    $candidate = $unit;
                }
                $current = $candidate;
            }
        }
        if ('' !== $current) {
            $pieces[] = $current;
        }

        return $pieces;
    }

    /**
     * @return list<string>
     */
    private static function sentences(string $text): array
    {
        $parts = preg_split('/(?<=[.!?…;:])\s+/u', trim($text), -1, \PREG_SPLIT_NO_EMPTY);

        return false === $parts ? [$text] : $parts;
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $parts = preg_split('/\s+/u', trim($text), -1, \PREG_SPLIT_NO_EMPTY);

        return false === $parts ? [$text] : $parts;
    }

    /**
     * @param non-empty-list<ChunkBlock> $blocks
     * @param list<string>               $sectionPath
     */
    private function buildChunk(int $index, array $blocks, array $sectionPath, FileName $fileName): Chunk
    {
        $content = implode("\n\n", array_map(static fn (ChunkBlock $block): string => $block->text, $blocks));
        $pages = array_values(array_filter(
            array_map(static fn (ChunkBlock $block): ?int => $block->page, $blocks),
            static fn (?int $page): bool => null !== $page,
        ));

        $context = 'Documento: '.$fileName->value;
        if ([] !== $sectionPath) {
            $context .= "\nSección: ".implode(Chunk::SECTION_SEPARATOR, $sectionPath);
        }

        return new Chunk(
            $index,
            $content,
            $context."\n\n".$content,
            $this->tokens->count($content),
            [] === $pages ? null : min($pages),
            [] === $pages ? null : max($pages),
            $sectionPath,
        );
    }
}
