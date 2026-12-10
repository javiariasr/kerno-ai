<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\User\Exception\InvalidHashedPassword;
use App\IdentityAccess\Domain\User\HashedPassword;
use PHPUnit\Framework\TestCase;

final class HashedPasswordTest extends TestCase
{
    public function testKeepsTheHash(): void
    {
        $hash = '$argon2id$v=19$m=65536,t=4,p=1$c2FsdA$aGFzaA';

        self::assertSame($hash, (new HashedPassword($hash))->value);
    }

    public function testRejectsEmptyHash(): void
    {
        $this->expectException(InvalidHashedPassword::class);

        new HashedPassword('');
    }

    public function testRejectsHashLongerThanColumn(): void
    {
        $this->expectException(InvalidHashedPassword::class);

        new HashedPassword(str_repeat('x', 256));
    }

    public function testValueIsHiddenFromDumps(): void
    {
        self::assertStringNotContainsString('hash-secreto', print_r(new HashedPassword('hash-secreto'), true));
    }
}
