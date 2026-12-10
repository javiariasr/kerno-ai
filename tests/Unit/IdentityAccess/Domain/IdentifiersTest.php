<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Domain;

use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\User\UserId;
use PHPUnit\Framework\TestCase;

final class IdentifiersTest extends TestCase
{
    public function testUserIdAndDepartmentIdAreNeverEqual(): void
    {
        $value = '019b0a3c-7d2e-7c41-9f3a-2b6d8e1f4a5c';

        self::assertFalse((new UserId($value))->equals(new DepartmentId($value)));
        self::assertTrue((new UserId($value))->equals(new UserId($value)));
    }
}
