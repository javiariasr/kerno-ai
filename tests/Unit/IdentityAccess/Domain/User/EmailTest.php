<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\Exception\InvalidEmail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailTest extends TestCase
{
    public function testNormalizesCaseAndSurroundingSpaces(): void
    {
        self::assertSame('ana.garcia@empresa.es', (new Email('  Ana.Garcia@Empresa.ES '))->value);
    }

    public function testEqualityIgnoresOriginalCase(): void
    {
        self::assertTrue((new Email('ANA@empresa.es'))->equals(new Email('ana@EMPRESA.es')));
        self::assertFalse((new Email('ana@empresa.es'))->equals(new Email('luis@empresa.es')));
    }

    #[DataProvider('invalidEmails')]
    public function testRejectsInvalidEmails(string $value): void
    {
        $this->expectException(InvalidEmail::class);

        new Email($value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEmails(): iterable
    {
        yield 'vacío' => [''];
        yield 'sin arroba' => ['ana.empresa.es'];
        yield 'sin dominio' => ['ana@'];
        yield 'con espacios dentro' => ['ana garcia@empresa.es'];
        yield 'más de 180 caracteres' => [str_repeat('a', 64).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.es'];
    }
}
