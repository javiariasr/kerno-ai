<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Infrastructure\Persistence;

use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Infrastructure\Persistence\Doctrine\Type\DepartmentCodeType;
use App\IdentityAccess\Infrastructure\Persistence\Doctrine\Type\EmailType;
use App\IdentityAccess\Infrastructure\Persistence\Doctrine\Type\UserIdType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use PHPUnit\Framework\TestCase;

final class DbalTypesTest extends TestCase
{
    private const string ID = '019b0a3c-7d2e-7c41-9f3a-2b6d8e1f4a5c';

    public function testUuidTypeConvertsBothWays(): void
    {
        $type = new UserIdType();
        $platform = new PostgreSQLPlatform();

        $id = $type->convertToPHPValue(self::ID, $platform);
        self::assertInstanceOf(UserId::class, $id);
        self::assertSame(self::ID, $type->convertToDatabaseValue($id, $platform));
        self::assertSame(self::ID, $type->convertToDatabaseValue(strtoupper(self::ID), $platform));
        self::assertNull($type->convertToPHPValue(null, $platform));
        self::assertNull($type->convertToDatabaseValue(null, $platform));
    }

    public function testUuidTypeRejectsMalformedValues(): void
    {
        $this->expectException(InvalidType::class);

        (new UserIdType())->convertToDatabaseValue('no-es-un-uuid', new PostgreSQLPlatform());
    }

    public function testStringValueTypesConvertBothWays(): void
    {
        $platform = new PostgreSQLPlatform();

        $email = (new EmailType())->convertToPHPValue('ana@empresa.es', $platform);
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('ana@empresa.es', (new EmailType())->convertToDatabaseValue($email, $platform));

        $code = (new DepartmentCodeType())->convertToPHPValue('COM', $platform);
        self::assertInstanceOf(DepartmentCode::class, $code);
        self::assertSame('COM', (new DepartmentCodeType())->convertToDatabaseValue($code, $platform));
    }

    public function testInvalidValueFromDatabaseIsReportedAsConversionError(): void
    {
        $this->expectException(ValueNotConvertible::class);

        (new DepartmentCodeType())->convertToPHPValue('minusculas', new PostgreSQLPlatform());
    }
}
