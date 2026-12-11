<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Chunking;

use App\DocumentIngestion\Domain\Chunking\Chunk;
use App\DocumentIngestion\Domain\Chunking\ChunkingPolicy;
use App\DocumentIngestion\Domain\Chunking\StructuralChunker;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Extraction\DocumentElement;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Extraction\TableContent;
use App\Tests\Support\DocumentIngestion\WordTokenCounter;
use PHPUnit\Framework\TestCase;

/**
 * Con WordTokenCounter (un token por palabra) y una política pequeña
 * (objetivo 20, máximo 30, solapamiento 25 % = 5 tokens) los cortes se
 * pueden calcular a mano.
 */
final class StructuralChunkerTest extends TestCase
{
    private StructuralChunker $chunker;

    protected function setUp(): void
    {
        $this->chunker = new StructuralChunker(new WordTokenCounter(), new ChunkingPolicy(20, 30, 0.25));
    }

    public function testFillsUpToTargetAndOverlapsWithWholeSentences(): void
    {
        $p1 = self::sentence('a', 8).' '.self::sentence('b', 4);   // 12
        $p2 = self::sentence('c', 6).' '.self::sentence('f', 3);   // 9
        $p3 = self::sentence('d', 9);                              // 9
        $p4 = self::sentence('e', 6);                              // 6

        $chunks = $this->chunk([
            DocumentElement::heading('Alcance', 1, 1),
            DocumentElement::paragraph($p1, 1),
            DocumentElement::paragraph($p2, 1),
            DocumentElement::paragraph($p3, 2),
            DocumentElement::paragraph($p4, 2),
        ]);

        self::assertCount(2, $chunks);
        self::assertSame($p1."\n\n".$p2, $chunks[0]->content);
        self::assertSame(21, $chunks[0]->tokenCount);
        // Solo cabe la última frase de p2 (3 tokens); con la anterior serían 9.
        self::assertSame('f1 f2 f3.'."\n\n".$p3."\n\n".$p4, $chunks[1]->content);
        self::assertSame(18, $chunks[1]->tokenCount);
        self::assertSame([1, 1], [$chunks[0]->pageStart, $chunks[0]->pageEnd]);
        self::assertSame([1, 2], [$chunks[1]->pageStart, $chunks[1]->pageEnd], 'el solapamiento viene de la página 1');
        self::assertSame([0, 1], [$chunks[0]->index, $chunks[1]->index]);
    }

    public function testOverlapSpansSeveralShortBlocks(): void
    {
        $chunks = $this->chunk([
            DocumentElement::paragraph(self::sentence('a', 17), 1),
            DocumentElement::listItem('Uno.', 1),
            DocumentElement::listItem('Dos.', 2),
            DocumentElement::paragraph(self::sentence('b', 9), 2),
        ]);

        // Elementos de lista de 2 tokens: el solapamiento (5) recoge los dos
        // y se corta antes de la frase de 17 palabras.
        self::assertCount(2, $chunks);
        self::assertSame("- Uno.\n\n- Dos.\n\n".self::sentence('b', 9), $chunks[1]->content);
        self::assertSame(1, $chunks[1]->pageStart);
    }

    public function testOverlapFallsBackToTheLastWordsOfALongSentence(): void
    {
        $chunks = $this->chunk([
            DocumentElement::paragraph(self::sentence('a', 21), 1),
            DocumentElement::paragraph(self::sentence('b', 4), 1),
        ]);

        self::assertCount(2, $chunks);
        self::assertSame('a17 a18 a19 a20 a21.'."\n\n".self::sentence('b', 4), $chunks[1]->content);
    }

    public function testNoOverlapAcrossSections(): void
    {
        $chunks = $this->chunk([
            DocumentElement::heading('A', 1, 1),
            DocumentElement::paragraph(self::sentence('a', 15), 1),
            DocumentElement::heading('B', 1, 1),
            DocumentElement::paragraph(self::sentence('b', 15), 1),
        ]);

        self::assertCount(2, $chunks);
        self::assertSame(self::sentence('b', 15), $chunks[1]->content);
        self::assertSame(['B'], $chunks[1]->sectionPath);
    }

    public function testParagraphLongerThanMaxIsSplitBySentences(): void
    {
        $sentences = [self::sentence('a', 12), self::sentence('b', 12), self::sentence('c', 12), self::sentence('d', 12)];

        $chunks = $this->chunk([DocumentElement::paragraph(implode(' ', $sentences), 4)]);

        self::assertCount(2, $chunks);
        self::assertSame($sentences[0].' '.$sentences[1], $chunks[0]->content);
        self::assertSame('b8 b9 b10 b11 b12.'."\n\n".$sentences[2].' '.$sentences[3], $chunks[1]->content);
        self::assertSame(29, $chunks[1]->tokenCount);
        self::assertSame(4, $chunks[1]->pageStart);
    }

    public function testSentenceLongerThanMaxIsSplitByWords(): void
    {
        $chunks = $this->chunk([DocumentElement::paragraph(self::sentence('w', 70), 1)]);

        // Trozos de 30, 30 y 10 palabras. El solapamiento (5) no cabe delante
        // del segundo trozo (35 > 30), pero sí delante del tercero.
        self::assertSame([30, 30, 15], array_map(static fn (Chunk $c): int => $c->tokenCount, $chunks));
        self::assertStringStartsWith('w1 w2', $chunks[0]->content);
        self::assertStringStartsWith('w31 w32', $chunks[1]->content);
        self::assertSame('w56 w57 w58 w59 w60'."\n\n".'w61 w62 w63 w64 w65 w66 w67 w68 w69 w70.', $chunks[2]->content);
    }

    public function testSmallTableStaysWholeNextToItsParagraph(): void
    {
        $chunks = $this->chunk([
            DocumentElement::paragraph(self::sentence('p', 10), 2),
            DocumentElement::table(new TableContent([['Concepto', 'Precio'], ['Split', '85,00']], 1), 2),
        ]);

        self::assertCount(1, $chunks);
        self::assertSame(
            self::sentence('p', 10)."\n\n| Concepto | Precio |\n| --- | --- |\n| Split | 85,00 |",
            $chunks[0]->content,
        );
    }

    public function testLargeTableIsSplitByRowsRepeatingTheHeader(): void
    {
        $rows = [['Código', 'Precio']];
        for ($i = 1; $i <= 10; ++$i) {
            $rows[] = ['R'.$i, (string) $i];
        }

        $chunks = $this->chunk([DocumentElement::table(new TableContent($rows, 1), 3)]);

        // Cabecera 10 tokens + filas de 5: caben 4 filas por fragmento.
        self::assertCount(3, $chunks);
        $seen = [];
        foreach ($chunks as $chunk) {
            self::assertStringStartsWith("| Código | Precio |\n| --- | --- |\n", $chunk->content);
            self::assertLessThanOrEqual(30, $chunk->tokenCount);
            self::assertSame(3, $chunk->pageStart);
            foreach (\array_slice(explode("\n", $chunk->content), 2) as $line) {
                self::assertMatchesRegularExpression('/^\| R\d+ \| \d+ \|$/', $line, 'cada línea es una fila completa');
                $seen[] = $line;
            }
        }
        self::assertSame(array_map(static fn (int $i): string => \sprintf('| R%d | %d |', $i, $i), range(1, 10)), $seen, 'todas las filas una sola vez y en orden: sin solapamiento entre trozos de tabla');
    }

    public function testTableWithoutHeaderIsSplitWithoutSeparator(): void
    {
        $rows = [];
        for ($i = 1; $i <= 10; ++$i) {
            $rows[] = ['R'.$i, (string) $i];
        }

        $chunks = $this->chunk([DocumentElement::table(new TableContent($rows, 0), null)]);

        self::assertCount(2, $chunks);
        self::assertStringStartsWith('| R1 | 1 |', $chunks[0]->content);
        self::assertStringStartsWith('| R7 | 7 |', $chunks[1]->content);
        self::assertStringNotContainsString('---', $chunks[0]->content.$chunks[1]->content);
    }

    public function testRowLongerThanMaxIsNeverCut(): void
    {
        $longCell = self::sentence('x', 40);
        $chunks = $this->chunk([DocumentElement::table(new TableContent([['Texto', 'N'], ['corta', '1'], [$longCell, '2'], ['final', '3']], 1), 1)]);

        self::assertCount(3, $chunks);
        self::assertSame("| Texto | N |\n| --- | --- |\n| ".$longCell.' | 2 |', $chunks[1]->content);
        // Única excepción al máximo: una fila no se parte aunque no quepa.
        self::assertSame(54, $chunks[1]->tokenCount);
    }

    public function testTableCellsAreNormalizedAndPipesEscaped(): void
    {
        $chunks = $this->chunk([DocumentElement::table(new TableContent([['A', 'B', 'C'], ["x|y", "dos\n líneas"]], 1), 1)]);

        self::assertSame("| A | B | C |\n| --- | --- | --- |\n| x\\|y | dos líneas |  |", $chunks[0]->content);
    }

    public function testSectionPathFollowsHeadingLevels(): void
    {
        $chunks = $this->chunk([
            DocumentElement::paragraph('Preámbulo.', 1),
            DocumentElement::heading('A', 1, 1),
            DocumentElement::heading('B', 2, 1),
            DocumentElement::paragraph('En B.', 1),
            DocumentElement::heading('C', 3, 1),
            DocumentElement::paragraph('En C.', 1),
            DocumentElement::heading('D', 2, 2),
            DocumentElement::listItem('En D.', 2),
            DocumentElement::heading('Sin contenido', 1, 2),
            DocumentElement::heading('E', 1, 2),
            DocumentElement::caption('En E.', 2),
        ]);

        self::assertSame(
            [[], ['A', 'B'], ['A', 'B', 'C'], ['A', 'D'], ['E']],
            array_map(static fn (Chunk $c): array => $c->sectionPath, $chunks),
        );
        self::assertSame(['Preámbulo.', 'En B.', 'En C.', '- En D.', 'En E.'], array_map(static fn (Chunk $c): string => $c->content, $chunks));
        self::assertSame([0, 1, 2, 3, 4], array_map(static fn (Chunk $c): int => $c->index, $chunks));
        self::assertNull($chunks[0]->sectionLabel());
        self::assertSame('A › B › C', $chunks[2]->sectionLabel());
    }

    public function testEmbeddingTextCarriesDocumentAndSectionContext(): void
    {
        $chunks = $this->chunk([
            DocumentElement::paragraph('Sin sección.', null),
            DocumentElement::heading('Tarifas', 1, null),
            DocumentElement::heading('Mantenimiento', 2, null),
            DocumentElement::paragraph('Precio por equipo.', null),
        ]);

        self::assertSame("Documento: Propuesta.pdf\n\nSin sección.", $chunks[0]->embeddingText);
        self::assertSame("Documento: Propuesta.pdf\nSección: Tarifas › Mantenimiento\n\nPrecio por equipo.", $chunks[1]->embeddingText);
        self::assertSame('Precio por equipo.', $chunks[1]->content, 'los encabezados no se repiten en content');
    }

    public function testPageRangeIgnoresElementsWithoutPage(): void
    {
        $chunks = $this->chunk([
            DocumentElement::paragraph('Uno.', null),
            DocumentElement::paragraph('Dos.', 3),
            DocumentElement::paragraph('Tres.', 5),
        ]);
        $withoutPages = $this->chunk([DocumentElement::paragraph('Uno.', null)]);

        self::assertSame([3, 5], [$chunks[0]->pageStart, $chunks[0]->pageEnd]);
        self::assertSame([null, null], [$withoutPages[0]->pageStart, $withoutPages[0]->pageEnd]);
    }

    public function testDocumentWithoutContentProducesNoChunks(): void
    {
        self::assertSame([], $this->chunk([DocumentElement::heading('Portada', 1, 1), DocumentElement::heading('Índice', 1, 2)]));
        self::assertSame([], $this->chunk([]));
    }

    public function testDefaultPolicyNeverExceedsMaxTokens(): void
    {
        $chunker = new StructuralChunker(new WordTokenCounter(), ChunkingPolicy::default());
        $elements = [];
        for ($i = 1; $i <= 120; ++$i) {
            $elements[] = DocumentElement::paragraph(self::sentence('s'.$i.'w', 17).' '.self::sentence('t'.$i.'w', 9), intdiv($i, 10) + 1);
        }

        $chunks = $chunker->chunk(new ExtractedDocument($elements, 13), new FileName('largo.pdf'));

        self::assertGreaterThan(3, \count($chunks));
        foreach ($chunks as $position => $chunk) {
            self::assertLessThanOrEqual(800, $chunk->tokenCount);
            if ($position < \count($chunks) - 1) {
                self::assertGreaterThanOrEqual(650, $chunk->tokenCount);
            }
            if ($position > 0) {
                // Párrafos de 26 tokens: el solapamiento (78) son exactamente
                // los tres últimos párrafos del fragmento anterior.
                $previous = explode("\n\n", $chunks[$position - 1]->content);
                self::assertStringStartsWith(implode("\n\n", \array_slice($previous, -3))."\n\n", $chunk->content);
            }
        }
    }

    /**
     * @param list<DocumentElement> $elements
     *
     * @return list<Chunk>
     */
    private function chunk(array $elements): array
    {
        return $this->chunker->chunk(new ExtractedDocument($elements, null), new FileName('Propuesta.pdf'));
    }

    /**
     * Frase de $words palabras distintas que termina en punto: "a1 a2 … aN."
     */
    private static function sentence(string $prefix, int $words): string
    {
        return implode(' ', array_map(static fn (int $i): string => $prefix.$i, range(1, $words))).'.';
    }
}
