<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\User\Exception\PasswordTooWeak;
use App\IdentityAccess\Domain\User\PlainPassword;
use PHPUnit\Framework\TestCase;

final class PlainPasswordTest extends TestCase
{
    public function testAcceptsTwelveCharacters(): void
    {
        self::assertSame('abcdefghijkl', (new PlainPassword('abcdefghijkl'))->value);
    }

    public function testRejectsElevenCharacters(): void
    {
        $this->expectException(PasswordTooWeak::class);

        new PlainPassword('abcdefghijk');
    }

    public function testCountsCharactersNotBytes(): void
    {
        // 11 caracteres de 2 bytes = 22 bytes: sigue siendo demasiado corta.
        $this->expectException(PasswordTooWeak::class);

        new PlainPassword(str_repeat('ñ', 11));
    }

    public function testAcceptsMultibyteCharacters(): void
    {
        self::assertSame(str_repeat('ñ', 12), (new PlainPassword(str_repeat('ñ', 12)))->value);
    }

    public function testRejectsMoreThan4096Bytes(): void
    {
        $this->expectException(PasswordTooWeak::class);

        new PlainPassword(str_repeat('a', 4097));
    }

    public function testValueIsHiddenFromDumps(): void
    {
        $dump = print_r(new PlainPassword('secreto-de-prueba'), true);

        self::assertStringNotContainsString('secreto-de-prueba', $dump);
    }
}
