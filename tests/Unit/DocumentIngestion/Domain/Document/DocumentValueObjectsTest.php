<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Document;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\Exception\InvalidContentHash;
use App\DocumentIngestion\Domain\Document\Exception\InvalidFileName;
use App\DocumentIngestion\Domain\Document\Exception\UnsupportedDocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\Shared\Domain\Exception\InvalidUuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentValueObjectsTest extends TestCase
{
    public function testContentHashIsNormalizedToLowercase(): void
    {
        $hash = new ContentHash(strtoupper(hash('sha256', 'kerno')));

        self::assertSame(hash('sha256', 'kerno'), $hash->value);
        self::assertTrue($hash->equals(new ContentHash(hash('sha256', 'kerno'))));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidHashes(): iterable
    {
        yield 'vacío' => [''];
        yield '63 caracteres' => [substr(hash('sha256', 'x'), 1)];
        yield '65 caracteres' => [hash('sha256', 'x').'a'];
        yield 'no hexadecimal' => [str_repeat('g', 64)];
        yield 'md5' => [md5('x')];
        yield 'con espacios' => [' '.hash('sha256', 'x')];
        yield 'con salto de línea final' => [hash('sha256', 'x')."\n"];
    }

    #[DataProvider('invalidHashes')]
    public function testRejectsInvalidHashes(string $value): void
    {
        $this->expectException(InvalidContentHash::class);
        new ContentHash($value);
    }

    /**
     * @return iterable<string, array{string, DocumentFormat}>
     */
    public static function supportedMimeTypes(): iterable
    {
        yield 'pdf' => ['application/pdf', DocumentFormat::Pdf];
        yield 'pdf con parámetros de finfo' => ['application/pdf; charset=binary', DocumentFormat::Pdf];
        yield 'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', DocumentFormat::Docx];
        yield 'xlsx en mayúsculas' => ['APPLICATION/VND.OPENXMLFORMATS-OFFICEDOCUMENT.SPREADSHEETML.SHEET', DocumentFormat::Xlsx];
        yield 'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', DocumentFormat::Pptx];
    }

    #[DataProvider('supportedMimeTypes')]
    public function testFormatFromMimeType(string $mimeType, DocumentFormat $expected): void
    {
        self::assertSame($expected, DocumentFormat::fromMimeType($mimeType));
        self::assertSame($expected->value, $expected->extension());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedMimeTypes(): iterable
    {
        yield 'doc antiguo' => ['application/msword'];
        yield 'zip' => ['application/zip'];
        yield 'binario genérico' => ['application/octet-stream'];
        yield 'texto' => ['text/plain'];
        yield 'imagen' => ['image/png'];
        yield 'vacío' => [''];
    }

    #[DataProvider('unsupportedMimeTypes')]
    public function testRejectsOtherMimeTypes(string $mimeType): void
    {
        $this->expectException(UnsupportedDocumentFormat::class);
        DocumentFormat::fromMimeType($mimeType);
    }

    #[DataProvider('supportedMimeTypes')]
    public function testTryFromMimeTypeReturnsTheFormat(string $mimeType, DocumentFormat $expected): void
    {
        self::assertSame($expected, DocumentFormat::tryFromMimeType($mimeType));
    }

    #[DataProvider('unsupportedMimeTypes')]
    public function testTryFromMimeTypeReturnsNullForOtherTypes(string $mimeType): void
    {
        self::assertNull(DocumentFormat::tryFromMimeType($mimeType));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sanitizedFileNames(): iterable
    {
        yield 'sin cambios' => ['Tarifas 2027.xlsx', 'Tarifas 2027.xlsx'];
        yield 'ruta de Windows' => ['C:\\fakepath\\Propuesta.pdf', 'Propuesta.pdf'];
        yield 'ruta relativa con ..' => ['../../etc/passwd.pdf', 'passwd.pdf'];
        yield 'caracteres de control' => ["Acta\x00\x1F final.docx", 'Acta final.docx'];
        yield 'espacios repetidos' => ["  Oferta \t  cliente\n.pdf ", 'Oferta cliente .pdf'];
        yield 'acentos y eñes' => ['Año fiscal – España.pdf', 'Año fiscal – España.pdf'];
    }

    #[DataProvider('sanitizedFileNames')]
    public function testFileNameIsSanitized(string $raw, string $expected): void
    {
        self::assertSame($expected, (new FileName($raw))->value);
    }

    public function testLongFileNameKeepsItsExtension(): void
    {
        $name = new FileName(str_repeat('ñ', 300).'.xlsx');

        self::assertSame(FileName::MAX_LENGTH, mb_strlen($name->value));
        self::assertStringEndsWith('ñ.xlsx', $name->value);
        self::assertSame('xlsx', $name->extension());
    }

    public function testLongNameWithoutRealExtensionIsCut(): void
    {
        $name = new FileName(str_repeat('a', 200).'.'.str_repeat('b', 100));

        self::assertSame(FileName::MAX_LENGTH, mb_strlen($name->value));
    }

    public function testExtension(): void
    {
        self::assertSame('pdf', (new FileName('Informe.PDF'))->extension());
        self::assertSame('', (new FileName('LEEME'))->extension());
        self::assertSame('', (new FileName('.oculto'))->extension());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidFileNames(): iterable
    {
        yield 'vacío' => [''];
        yield 'solo espacios' => ['   '];
        yield 'solo una carpeta' => ['carpeta/'];
        yield 'punto' => ['.'];
        yield 'dos puntos' => ['a/..'];
        yield 'solo control' => ["\x01\x02"];
        yield 'no UTF-8' => ["informe\xB1.pdf"];
    }

    #[DataProvider('invalidFileNames')]
    public function testRejectsNamesWithoutAFile(string $raw): void
    {
        $this->expectException(InvalidFileName::class);
        new FileName($raw);
    }

    public function testExternalIdsAreValidatedAsUuids(): void
    {
        self::assertSame('019b0f00-0000-7000-8000-0000000000d1', (new OwningDepartmentId('019B0F00-0000-7000-8000-0000000000D1'))->value);
        self::assertFalse((new OwningDepartmentId('019b0f00-0000-7000-8000-0000000000d1'))->equals(new DocumentId('019b0f00-0000-7000-8000-0000000000d1')));

        $this->expectException(InvalidUuid::class);
        new OwningDepartmentId('departamento-comercial');
    }
}
