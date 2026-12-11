<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Domain\Department;

use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\IdentityAccess\Domain\Department\Exception\InvalidDepartmentCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DepartmentCodeTest extends TestCase
{
    #[DataProvider('validCodes')]
    public function testAcceptsValidCodes(string $value): void
    {
        self::assertSame($value, (new DepartmentCode($value))->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validCodes(): iterable
    {
        yield 'mínimo 2' => ['DI'];
        yield 'letras' => ['COMERCIAL'];
        yield 'con dígitos y guion bajo' => ['TALLER_2'];
        yield 'máximo 32' => [str_repeat('A', 32)];
    }

    #[DataProvider('invalidCodes')]
    public function testRejectsInvalidCodes(string $value): void
    {
        $this->expectException(InvalidDepartmentCode::class);

        new DepartmentCode($value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidCodes(): iterable
    {
        yield 'vacío' => [''];
        yield 'un carácter' => ['A'];
        yield '33 caracteres' => [str_repeat('A', 33)];
        yield 'minúsculas' => ['comercial'];
        yield 'guion medio' => ['TALLER-2'];
        yield 'espacio' => ['TALLER 2'];
        yield 'acento' => ['DIRECCIÓN'];
        yield 'espacio final' => ['TALLER '];
        yield 'salto de línea final' => ["TALLER\n"];
    }

    public function testEquality(): void
    {
        self::assertTrue((new DepartmentCode('DIR'))->equals(new DepartmentCode('DIR')));
        self::assertFalse((new DepartmentCode('DIR'))->equals(new DepartmentCode('COM')));
    }
}
