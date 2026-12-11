<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\Docling;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Extraction\DocumentElement;
use App\DocumentIngestion\Domain\Extraction\ElementType;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Infrastructure\Docling\DoclingDocumentMapper;
use App\Tests\Support\DocumentIngestion\DoclingFixture;
use PHPUnit\Framework\TestCase;

final class DoclingDocumentMapperTest extends TestCase
{
    public function testTextPdfKeepsReadingOrderPagesAndTable(): void
    {
        $document = DoclingFixture::extracted('pdf-texto');

        self::assertSame(2, $document->pageCount);
        self::assertSame(
            [
                'heading:2:1 Propuesta de mantenimiento preventivo 2027',
                'paragraph:1',
                'heading:2:1 1. Alcance del servicio',
                'paragraph:1',
                'list_item:1',
                'list_item:1',
                'list_item:1',
                'heading:2:1 2. Condiciones generales',
                'paragraph:1',
                'heading:2:2 3. Tarifas',
                'paragraph:2',
                'table:2',
                'heading:2:2 4. Garantía',
                'paragraph:2',
            ],
            self::outline($document),
        );

        $table = $document->elements[11]->table;
        self::assertNotNull($table);
        self::assertSame(1, $table->headerRowCount);
        self::assertSame(['Concepto', 'Unidades', 'Precio unitario (EUR)', 'Total (EUR)'], $table->rows[0]);
        self::assertSame(['Split mural', '10', '85,00', '850,00'], $table->rows[1]);
        self::assertCount(4, $table->rows);
    }

    public function testScannedPdfKeepsTheHeadingHierarchyFromOcr(): void
    {
        $document = DoclingFixture::extracted('pdf-escaneado');

        self::assertSame(1, $document->pageCount);
        self::assertSame(
            [
                'Procedimiento de alta de clientes' => 2,
                'Requisitos previos' => 3,
                'Pasos' => 4,
                'Asignación de tarifa' => 5,
                'Excepciones' => 3,
            ],
            self::headings($document),
        );
        self::assertStringContainsString('CIF', $document->elements[3]->text);
        self::assertSame(['Pyme', 'T2', '5 %'], $document->elements[10]->table?->rows[2]);
    }

    public function testDocxHasNoPagesAndNestsContentUnderHeadings(): void
    {
        $document = DoclingFixture::extracted('docx');

        self::assertNull($document->pageCount);
        foreach ($document->elements as $element) {
            self::assertNull($element->page);
        }
        self::assertSame(
            [
                'Procedimiento de alta de clientes' => 2,
                'Requisitos previos' => 3,
                'Pasos' => 3,
                'Asignación de tarifa' => 4,
                'Excepciones' => 3,
            ],
            self::headings($document),
        );
        self::assertSame(
            [
                'Comprobar que el cliente no existe ya en el ERP.',
                'Registrar los datos fiscales y de contacto.',
                'Asignar la tarifa comercial correspondiente.',
                'Enviar el correo de bienvenida.',
            ],
            self::texts($document, ElementType::ListItem),
        );
    }

    public function testXlsxSheetBecomesAHeadingAndTheTableKeepsEveryRow(): void
    {
        $document = DoclingFixture::extracted('xlsx');

        self::assertSame(1, $document->pageCount);
        self::assertCount(2, $document->elements);
        self::assertSame(['tarifas' => 1], self::headings($document));

        $table = $document->elements[1]->table;
        self::assertNotNull($table);
        self::assertSame(1, $table->headerRowCount);
        self::assertSame(['Código', 'Descripción', 'Unidad', 'Precio (EUR)', 'IVA (%)'], $table->rows[0]);
        self::assertCount(8, $table->rows);
        // Docling lee el valor de la celda, no el formato: "42,50" llega como "42.5".
        self::assertSame(['MO-010', 'Hora de técnico oficial', 'hora', '42.5', '21'], $table->rows[4]);
    }

    public function testPptxSlideTitleIsTheFirstShortText(): void
    {
        $document = DoclingFixture::extracted('pptx');

        self::assertSame(3, $document->pageCount);
        self::assertSame(
            [
                'heading:1:1 Plan comercial 2027',
                'paragraph:1',
                'heading:1:2 Objetivos del año',
                'list_item:2',
                'list_item:2',
                'list_item:2',
                'heading:1:3 Precios de referencia',
                'table:3',
            ],
            self::outline($document),
        );
        self::assertSame([['Servicio', 'Precio (EUR)'], ['Revisión anual', '85,00'], ['Urgencia 24 h', '140,00']], $document->elements[7]->table?->rows);
    }

    public function testSlideWithoutAShortFirstTextGetsANumberedHeading(): void
    {
        $document = (new DoclingDocumentMapper())->map([
            'body' => self::children('#/groups/0', '#/groups/1'),
            'groups' => [
                ['label' => 'chapter', 'name' => 'slide-0'] + self::children('#/texts/0'),
                ['label' => 'chapter', 'name' => 'slide-1'] + self::children('#/tables/0'),
            ],
            'texts' => [self::text('text', str_repeat('Texto largo de la diapositiva. ', 10), 1)],
            'tables' => [self::tableItem([[self::cell('A', true)], [self::cell('1')]], 2)],
            'pages' => ['1' => [], '2' => []],
        ], DocumentFormat::Pptx);

        self::assertSame(['heading:1:1 Diapositiva 1', 'paragraph:1', 'heading:1:2 Diapositiva 2', 'table:2'], self::outline($document));
    }

    public function testTitleIsLevelOneAndSectionHeadersGoBelowIt(): void
    {
        $document = self::map([
            self::text('title', 'Manual de calidad', 1),
            self::text('section_header', 'Ámbito', 1, level: 1),
            self::text('section_header', 'Exclusiones', 1, level: 2),
            self::text('text', 'Contenido.', 1),
        ]);

        self::assertSame(['Manual de calidad' => 1, 'Ámbito' => 2, 'Exclusiones' => 3], self::headings($document));
    }

    public function testFurnitureAndPageHeadersAreSkipped(): void
    {
        $footer = self::text('text', 'Página 1 de 3', 1);
        $footer['content_layer'] = 'furniture';

        $document = self::map([
            self::text('page_header', 'Empresa S.L.', 1),
            $footer,
            self::text('text', '   ', 1),
            self::text('footnote', 'Nota al pie con datos.', 1),
            self::text('caption', 'Figura 1. Esquema.', 1),
            self::text('code', 'SELECT 1', 1),
        ]);

        self::assertSame(['paragraph:1', 'caption:1', 'paragraph:1'], self::outline($document));
        self::assertSame(['Nota al pie con datos.', 'SELECT 1'], self::texts($document, ElementType::Paragraph));
    }

    public function testTableCaptionFollowsTheTableAndEmptyRowsAreDropped(): void
    {
        $document = (new DoclingDocumentMapper())->map([
            'body' => self::children('#/tables/0', '#/texts/0'),
            'groups' => [],
            'texts' => [self::text('caption', 'Tabla 1. Precios.', 1)],
            'tables' => [self::tableItem([
                [self::cell('Concepto', true), self::cell('Precio', true)],
                [self::cell('Unidad', true), self::cell('EUR', true)],
                [self::cell(''), self::cell(' ')],
                [self::cell('Revisión'), self::cell('85')],
            ], 1, captions: ['#/texts/0'])],
            'pages' => ['1' => []],
        ], DocumentFormat::Pdf);

        self::assertSame(['table:1', 'caption:1'], self::outline($document));
        $table = $document->elements[0]->table;
        self::assertNotNull($table);
        self::assertSame(2, $table->headerRowCount);
        self::assertSame([['Concepto', 'Precio'], ['Unidad', 'EUR'], ['Revisión', '85']], $table->rows);
    }

    public function testEmptyTableIsSkipped(): void
    {
        $document = (new DoclingDocumentMapper())->map([
            'body' => self::children('#/tables/0'),
            'groups' => [],
            'texts' => [],
            'tables' => [self::tableItem([[self::cell('')]], 1)],
            'pages' => [],
        ], DocumentFormat::Pdf);

        self::assertSame([], $document->elements);
        self::assertNull($document->pageCount);
        self::assertFalse($document->hasContent());
    }

    public function testAnItemReferencedTwiceIsEmittedOnce(): void
    {
        $document = (new DoclingDocumentMapper())->map([
            'body' => self::children('#/texts/0', '#/texts/0'),
            'groups' => [],
            'texts' => [self::text('text', 'Una vez.', null) + self::children('#/texts/0')],
            'tables' => [],
        ], DocumentFormat::Docx);

        self::assertSame(['Una vez.'], self::texts($document, ElementType::Paragraph));
    }

    public function testUnknownReferenceIsRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        (new DoclingDocumentMapper())->map(['body' => self::children('#/texts/7'), 'texts' => []], DocumentFormat::Pdf);
    }

    public function testDocumentWithoutBodyIsRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        (new DoclingDocumentMapper())->map(['texts' => []], DocumentFormat::Pdf);
    }

    /**
     * @param list<array<string, mixed>> $texts
     */
    private static function map(array $texts): ExtractedDocument
    {
        return (new DoclingDocumentMapper())->map([
            'body' => self::children(...array_map(static fn (int $i): string => '#/texts/'.$i, array_keys($texts))),
            'groups' => [],
            'texts' => $texts,
            'tables' => [],
            'pages' => ['1' => []],
        ], DocumentFormat::Pdf);
    }

    /**
     * @return array{children: list<array{'$ref': string}>}
     */
    private static function children(string ...$refs): array
    {
        return ['children' => array_values(array_map(static fn (string $ref): array => ['$ref' => $ref], $refs))];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $label, string $text, ?int $page, ?int $level = null): array
    {
        $item = [
            'label' => $label,
            'text' => $text,
            'content_layer' => 'body',
            'prov' => null === $page ? [] : [['page_no' => $page]],
            'children' => [],
        ];
        if (null !== $level) {
            $item['level'] = $level;
        }

        return $item;
    }

    /**
     * @param list<list<array<string, mixed>>> $grid
     * @param list<string>                     $captions
     *
     * @return array<string, mixed>
     */
    private static function tableItem(array $grid, int $page, array $captions = []): array
    {
        return [
            'label' => 'table',
            'content_layer' => 'body',
            'prov' => [['page_no' => $page]],
            'children' => [],
            'captions' => array_map(static fn (string $ref): array => ['$ref' => $ref], $captions),
            'data' => ['grid' => $grid],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function cell(string $text, bool $header = false): array
    {
        return ['text' => $text, 'column_header' => $header];
    }

    /**
     * "tipo:página" y, en los encabezados, "heading:nivel:página texto".
     *
     * @return list<string>
     */
    private static function outline(ExtractedDocument $document): array
    {
        return array_map(static function (DocumentElement $element): string {
            $page = null === $element->page ? '-' : (string) $element->page;

            return ElementType::Heading === $element->type
                ? \sprintf('heading:%d:%s %s', $element->headingLevel, $page, $element->text)
                : $element->type->value.':'.$page;
        }, $document->elements);
    }

    /**
     * @return array<string, int|null>
     */
    private static function headings(ExtractedDocument $document): array
    {
        $headings = [];
        foreach ($document->elements as $element) {
            if (ElementType::Heading === $element->type) {
                $headings[$element->text] = $element->headingLevel;
            }
        }

        return $headings;
    }

    /**
     * @return list<string>
     */
    private static function texts(ExtractedDocument $document, ElementType $type): array
    {
        return array_values(array_map(
            static fn (DocumentElement $element): string => $element->text,
            array_filter($document->elements, static fn (DocumentElement $element): bool => $type === $element->type),
        ));
    }
}
