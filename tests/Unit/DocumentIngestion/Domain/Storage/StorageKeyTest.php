<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Storage;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Storage\Exception\InvalidStorageKey;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorageKeyTest extends TestCase
{
    private const string DEPARTMENT = '019b0f00-0000-7000-8000-0000000000d1';
    private const string OTHER_DEPARTMENT = '019b0f00-0000-7000-8000-0000000000d2';
    private const string DOCUMENT = '019b0f00-0000-7000-8000-0000000000a1';

    public function testOriginalKeyStartsWithTheDepartment(): void
    {
        $key = StorageKey::forOriginal(new OwningDepartmentId(self::DEPARTMENT), new DocumentId(self::DOCUMENT), DocumentFormat::Xlsx);

        self::assertSame(self::DEPARTMENT.'/'.self::DOCUMENT.'/original.xlsx', $key->value);
        self::assertTrue($key->departmentId()->equals(new OwningDepartmentId(self::DEPARTMENT)));
        self::assertTrue($key->documentId()->equals(new DocumentId(self::DOCUMENT)));
        self::assertTrue($key->belongsTo(new OwningDepartmentId(self::DEPARTMENT), new DocumentId(self::DOCUMENT)));
        self::assertFalse($key->belongsTo(new OwningDepartmentId(self::OTHER_DEPARTMENT), new DocumentId(self::DOCUMENT)));
    }

    public function testArtifactKey(): void
    {
        $key = StorageKey::forArtifact(new OwningDepartmentId(self::DEPARTMENT), new DocumentId(self::DOCUMENT), 'extraction.json');

        self::assertSame(self::DEPARTMENT.'/'.self::DOCUMENT.'/extraction.json', $key->value);
        self::assertTrue($key->equals(new StorageKey($key->value)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidArtifactNames(): iterable
    {
        yield 'subcarpeta' => ['a/b.json'];
        yield 'subir de carpeta' => ['../x.json'];
        yield 'sin extensión' => ['extraction'];
        yield 'mayúsculas' => ['Extraction.json'];
        yield 'oculto' => ['.json'];
        yield 'pisa el original' => ['original.pdf'];
        yield 'salto de línea final' => ["extraction.json\n"];
    }

    #[DataProvider('invalidArtifactNames')]
    public function testRejectsUnsafeArtifactNames(string $name): void
    {
        $this->expectException(InvalidStorageKey::class);
        StorageKey::forArtifact(new OwningDepartmentId(self::DEPARTMENT), new DocumentId(self::DOCUMENT), $name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'vacía' => [''];
        yield 'absoluta' => ['/'.self::DEPARTMENT.'/'.self::DOCUMENT.'/original.pdf'];
        yield 'con ..' => [self::DEPARTMENT.'/../'.self::DOCUMENT.'/original.pdf'];
        yield 'sin departamento' => [self::DOCUMENT.'/original.pdf'];
        yield 'departamento no uuid' => ['comercial/'.self::DOCUMENT.'/original.pdf'];
        yield 'barra invertida' => [self::DEPARTMENT.'\\'.self::DOCUMENT.'\\original.pdf'];
        yield 'nivel de más' => [self::DEPARTMENT.'/'.self::DOCUMENT.'/x/original.pdf'];
        yield 'uuid en mayúsculas' => [strtoupper(self::DEPARTMENT).'/'.self::DOCUMENT.'/original.pdf'];
        yield 'salto de línea final' => [self::DEPARTMENT.'/'.self::DOCUMENT."/original.pdf\n"];
    }

    #[DataProvider('invalidKeys')]
    public function testRejectsKeysOutsideTheLayout(string $value): void
    {
        $this->expectException(InvalidStorageKey::class);
        new StorageKey($value);
    }
}
