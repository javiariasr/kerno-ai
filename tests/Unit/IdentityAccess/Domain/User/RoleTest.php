<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\User\Role;
use PHPUnit\Framework\TestCase;

final class RoleTest extends TestCase
{
    public function testValuesAreTheSymfonyRoleNames(): void
    {
        // security.yaml (role_hierarchy, access_control) depende de estos valores.
        self::assertSame(['ROLE_ADMIN', 'ROLE_MANAGER', 'ROLE_USER'], array_map(static fn (Role $r): string => $r->value, Role::cases()));
    }
}
