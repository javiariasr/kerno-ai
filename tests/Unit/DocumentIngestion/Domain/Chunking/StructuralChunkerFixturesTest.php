<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Chunking;

use App\DocumentIngestion\Domain\Chunking\Chunk;
use App\DocumentIngestion\Domain\Chunking\ChunkingPolicy;
use App\DocumentIngestion\Domain\Chunking\StructuralChunker;
use App\DocumentIngestion\Domain\Document\FileName;
use App\Tests\Support\DocumentIngestion\DoclingFixture;
use App\Tests\Support\DocumentIngestion\WordTokenCounter;
use PHPUnit\Framework\TestCase;

/**
 * El chunker sobre las respuestas reales de docling-serve grabadas en el
 * paso 0 (tests/Fixtures/Docling).
 */
final class StructuralChunkerFixturesTest extends TestCase
{
    public function testTextPdfWithFlatHeadingsAndATableOnPageTwo(): void
    {
        $document = DoclingFixture::extracted('pdf-texto');
        $chunks = self::chunker()->chunk($document, new FileName('propuesta-texto.pdf'));

        self::assertSame(2, $document->pageCount);
        // En este PDF Docling no infiere niveles: cada encabezado sustituye al anterior.
        self::assertSame(
            ['Propuesta de mantenimiento preventivo 2027', '1. Alcance del servicio', '2. Condiciones generales', '3. Tarifas', '4. Garantía'],
            self::labels($chunks),
        );
        self::assertSame([[1, 1], [1, 1], [1, 1], [2, 2], [2, 2]], self::pages($chunks));

        self::assertStringContainsString('- Revisión trimestral de unidades interiores y exteriores.', $chunks[1]->content);
        self::assertStringContainsString(
            "| Concepto | Unidades | Precio unitario (EUR) | Total (EUR) |\n| --- | --- | --- | --- |\n| Split mural | 10 | 85,00 | 850,00 |",
            $chunks[3]->content,
        );
        self::assertStringStartsWith("Documento: propuesta-texto.pdf\nSección: 3. Tarifas\n\nLos precios se expresan en euros", $chunks[3]->embeddingText);
    }

    public function testScannedPdfIsReadThroughOcr(): void
    {
        $chunks = self::chunker()->chunk(DoclingFixture::extracted('pdf-escaneado'), new FileName('procedimiento-escaneado.pdf'));

        self::assertCount(5, $chunks);
        self::assertStringContainsString('CIF, la dirección fiscal', $chunks[1]->content);
        self::assertStringContainsString('| Pyme | T2 | 5 % |', $chunks[3]->content);
        // Los niveles salen de do_pdf_heading_hierarchy (heurística por estilo):
        // aquí "Pasos" queda bajo "Requisitos previos", y el chunker lo respeta.
        self::assertSame(
            ['Procedimiento de alta de clientes', 'Requisitos previos', 'Pasos', 'Asignación de tarifa'],
            $chunks[3]->sectionPath,
        );
        self::assertSame(['Procedimiento de alta de clientes', 'Excepciones'], $chunks[4]->sectionPath);
        self::assertSame([[1, 1], [1, 1], [1, 1], [1, 1], [1, 1]], self::pages($chunks));
    }

    public function testDocxHasHierarchyButNoPages(): void
    {
        $document = DoclingFixture::extracted('docx');
        $chunks = self::chunker()->chunk($document, new FileName('procedimiento.docx'));

        self::assertNull($document->pageCount);
        self::assertSame(
            [
                'Procedimiento de alta de clientes',
                'Procedimiento de alta de clientes › Requisitos previos',
                'Procedimiento de alta de clientes › Pasos',
                'Procedimiento de alta de clientes › Pasos › Asignación de tarifa',
                'Procedimiento de alta de clientes › Excepciones',
            ],
            self::labels($chunks),
        );
        self::assertSame(array_fill(0, 5, [null, null]), self::pages($chunks));
        self::assertSame(
            "- Comprobar que el cliente no existe ya en el ERP.\n\n- Registrar los datos fiscales y de contacto.\n\n- Asignar la tarifa comercial correspondiente.\n\n- Enviar el correo de bienvenida.",
            $chunks[2]->content,
        );
    }

    public function testXlsxSheetBecomesTheSection(): void
    {
        $chunks = self::chunker()->chunk(DoclingFixture::extracted('xlsx'), new FileName('tarifas.xlsx'));

        self::assertCount(1, $chunks);
        self::assertSame(['tarifas'], $chunks[0]->sectionPath);
        self::assertSame([[1, 1]], self::pages($chunks));
        self::assertSame(7, \count(self::priceRows($chunks[0])));
    }

    public function testXlsxTableSplitRepeatsTheHeaderAndKeepsEveryRowOnce(): void
    {
        $chunker = new StructuralChunker(new WordTokenCounter(), new ChunkingPolicy(40, 60, 0.12));
        $chunks = $chunker->chunk(DoclingFixture::extracted('xlsx'), new FileName('tarifas.xlsx'));

        self::assertCount(4, $chunks);
        $rows = [];
        foreach ($chunks as $chunk) {
            self::assertStringStartsWith(
                "| Código | Descripción | Unidad | Precio (EUR) | IVA (%) |\n| --- | --- | --- | --- | --- |\n",
                $chunk->content,
            );
            self::assertLessThanOrEqual(60, $chunk->tokenCount);
            self::assertSame(['tarifas'], $chunk->sectionPath);
            array_push($rows, ...self::priceRows($chunk));
        }

        self::assertSame(
            ['MP-001', 'MP-002', 'MP-003', 'MO-010', 'MO-011', 'DS-100', 'DS-101'],
            array_map(static fn (string $row): string => explode(' ', $row)[1], $rows),
        );
    }

    private static function chunker(): StructuralChunker
    {
        return new StructuralChunker(new WordTokenCounter(), ChunkingPolicy::default());
    }

    /**
     * @param list<Chunk> $chunks
     *
     * @return list<string|null>
     */
    private static function labels(array $chunks): array
    {
        return array_map(static fn (Chunk $chunk): ?string => $chunk->sectionLabel(), $chunks);
    }

    /**
     * @param list<Chunk> $chunks
     *
     * @return list<array{int|null, int|null}>
     */
    private static function pages(array $chunks): array
    {
        return array_map(static fn (Chunk $chunk): array => [$chunk->pageStart, $chunk->pageEnd], $chunks);
    }

    /**
     * @return list<string>
     */
    private static function priceRows(Chunk $chunk): array
    {
        return array_values(array_filter(
            explode("\n", $chunk->content),
            static fn (string $line): bool => 1 === preg_match('/^\| (MP|MO|DS)-\d{3} \|/', $line),
        ));
    }
}
