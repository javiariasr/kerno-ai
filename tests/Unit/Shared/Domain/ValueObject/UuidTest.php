<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain\ValueObject;

use App\Shared\Domain\Exception\InvalidUuid;
use App\Tests\Unit\Shared\Domain\ValueObject\Fixture\BarId;
use App\Tests\Unit\Shared\Domain\ValueObject\Fixture\FooId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UuidTest extends TestCase
{
    private const string V7 = '019b0a3c-7d2e-7c41-9f3a-2b6d8e1f4a5c';

    public function testAcceptsVersion4AndVersion7(): void
    {
        self::assertSame(self::V7, (new FooId(self::V7))->value);
        self::assertSame('3f2b8c1e-4a5d-4e6f-8a7b-9c0d1e2f3a4b', (string) new FooId('3f2b8c1e-4a5d-4e6f-8a7b-9c0d1e2f3a4b'));
    }

    public function testNormalizesToLowercase(): void
    {
        self::assertSame(self::V7, (new FooId(strtoupper(self::V7)))->value);
    }

    #[DataProvider('invalidValues')]
    public function testRejectsInvalidValues(string $value): void
    {
        $this->expectException(InvalidUuid::class);

        new FooId($value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'vacío' => [''];
        yield 'sin guiones' => ['019b0a3c7d2e7c419f3a2b6d8e1f4a5c'];
        yield 'nil' => ['00000000-0000-0000-0000-000000000000'];
        yield 'variante no RFC' => ['019b0a3c-7d2e-7c41-cf3a-2b6d8e1f4a5c'];
        yield 'caracteres no hexadecimales' => ['019b0a3c-7d2e-7c41-9f3a-2b6d8e1f4a5z'];
        yield 'con espacios' => [' '.self::V7];
        yield 'con salto de línea final' => [self::V7."\n"];
    }

    public function testEqualsComparesValueAndType(): void
    {
        $foo = new FooId(self::V7);

        self::assertTrue($foo->equals(new FooId(strtoupper(self::V7))));
        self::assertFalse($foo->equals(new FooId('3f2b8c1e-4a5d-4e6f-8a7b-9c0d1e2f3a4b')));
        self::assertFalse($foo->equals(new BarId(self::V7)));
    }
}
