<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\User\Exception\InvalidRole;
use App\IdentityAccess\Domain\User\Role;
use PHPUnit\Framework\TestCase;

final class RoleTest extends TestCase
{
    public function testValuesAreTheSymfonyRoleNames(): void
    {
        // security.yaml (role_hierarchy, access_control) depende de estos valores.
        self::assertSame(['ROLE_ADMIN', 'ROLE_MANAGER', 'ROLE_USER'], array_map(static fn (Role $r): string => $r->value, Role::cases()));
    }

    public function testGrantedRolesExpandTheHierarchy(): void
    {
        self::assertSame(['ROLE_ADMIN', 'ROLE_MANAGER', 'ROLE_USER'], Role::Admin->grantedRoles());
        self::assertSame(['ROLE_MANAGER', 'ROLE_USER'], Role::Manager->grantedRoles());
        self::assertSame(['ROLE_USER'], Role::User->grantedRoles());
    }

    public function testFromString(): void
    {
        self::assertSame(Role::Manager, Role::fromString('ROLE_MANAGER'));

        $this->expectException(InvalidRole::class);

        Role::fromString('ROLE_ROOT');
    }
}
