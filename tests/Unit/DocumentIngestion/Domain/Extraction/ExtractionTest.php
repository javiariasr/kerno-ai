<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Extraction;

use App\DocumentIngestion\Domain\Extraction\DocumentElement;
use App\DocumentIngestion\Domain\Extraction\ElementType;
use App\DocumentIngestion\Domain\Extraction\Exception\InvalidDocumentElement;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Extraction\TableContent;
use PHPUnit\Framework\TestCase;

final class ExtractionTest extends TestCase
{
    public function testElementsKeepTypeTextAndNullablePage(): void
    {
        $heading = DocumentElement::heading('  Tarifas ', 2, 3);
        $paragraph = DocumentElement::paragraph('Texto', null);

        self::assertSame(ElementType::Heading, $heading->type);
        self::assertSame('Tarifas', $heading->text);
        self::assertSame(2, $heading->headingLevel);
        self::assertSame(3, $heading->page);
        self::assertNull($paragraph->page);
        self::assertNull($paragraph->headingLevel);
    }

    public function testTableSplitsHeaderAndBodyRows(): void
    {
        $table = new TableContent([['Concepto', 'Precio'], ['Split', '85'], ['Cassette']], 1);

        self::assertSame([['Concepto', 'Precio']], $table->headerRows());
        self::assertSame([['Split', '85'], ['Cassette']], $table->bodyRows());
        self::assertSame(2, $table->columnCount());
        self::assertSame(ElementType::Table, DocumentElement::table($table, 1)->type);
    }

    public function testRejectsEmptyText(): void
    {
        $this->expectException(InvalidDocumentElement::class);
        DocumentElement::paragraph("  \n", 1);
    }

    public function testRejectsPageZero(): void
    {
        $this->expectException(InvalidDocumentElement::class);
        DocumentElement::paragraph('Texto', 0);
    }

    public function testRejectsHeadingLevelZero(): void
    {
        $this->expectException(InvalidDocumentElement::class);
        DocumentElement::heading('Título', 0, 1);
    }

    public function testRejectsEmptyTable(): void
    {
        $this->expectException(InvalidDocumentElement::class);
        new TableContent([], 0);
    }

    public function testRejectsMoreHeaderRowsThanRows(): void
    {
        $this->expectException(InvalidDocumentElement::class);
        new TableContent([['a']], 2);
    }

    public function testDocumentWithOnlyHeadingsHasNoContent(): void
    {
        self::assertFalse((new ExtractedDocument([DocumentElement::heading('Portada', 1, 1)], 1))->hasContent());
        self::assertFalse((new ExtractedDocument([], null))->hasContent());
        self::assertTrue((new ExtractedDocument([DocumentElement::heading('Portada', 1, 1), DocumentElement::caption('Figura 1', 1)], 1))->hasContent());
    }
}
