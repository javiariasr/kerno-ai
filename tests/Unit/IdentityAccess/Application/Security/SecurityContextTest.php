<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Application\Security;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Domain\User\Exception\InvalidEmail;
use App\IdentityAccess\Domain\User\Role;
use App\Shared\Domain\Exception\InvalidUuid;
use PHPUnit\Framework\TestCase;

final class SecurityContextTest extends TestCase
{
    private const string USER = '019b0a3c-0000-7000-8000-0000000000a1';
    private const string D1 = '019b0a3c-0000-7000-8000-0000000000d1';
    private const string D2 = '019b0a3c-0000-7000-8000-0000000000d2';
    private const string D3 = '019b0a3c-0000-7000-8000-0000000000d3';

    public function testNormalizesIdentityAndDepartments(): void
    {
        $context = SecurityContext::create(strtoupper(self::USER), ' Ana@Empresa.ES', Role::User, [self::D3, strtoupper(self::D1), self::D3, self::D2]);

        self::assertSame(self::USER, $context->userId);
        self::assertSame('ana@empresa.es', $context->email);
        self::assertSame('ROLE_USER', $context->role);
        self::assertSame([self::D1, self::D2, self::D3], $context->departmentIds, 'Únicos, en minúsculas y ordenados.');
        self::assertSame($context->departmentIds, $context->authorizedDepartmentIds());
    }

    public function testHasDepartment(): void
    {
        $context = SecurityContext::create(self::USER, 'ana@empresa.es', Role::User, [self::D1]);

        self::assertTrue($context->hasDepartment(self::D1));
        self::assertTrue($context->hasDepartment(strtoupper(self::D1)));
        self::assertFalse($context->hasDepartment(self::D2));
        self::assertTrue($context->hasAuthorizedDepartments());
    }

    public function testWithoutDepartmentsThereIsNoAuthorizedContext(): void
    {
        $context = SecurityContext::create(self::USER, 'ana@empresa.es', Role::User, []);

        self::assertSame([], $context->authorizedDepartmentIds());
        self::assertFalse($context->hasAuthorizedDepartments());
    }

    public function testRolesFollowTheHierarchy(): void
    {
        $admin = SecurityContext::create(self::USER, 'a@empresa.es', Role::Admin, []);
        $manager = SecurityContext::create(self::USER, 'a@empresa.es', Role::Manager, []);
        $user = SecurityContext::create(self::USER, 'a@empresa.es', Role::User, []);

        self::assertSame(['ROLE_ADMIN', 'ROLE_MANAGER', 'ROLE_USER'], $admin->roles);
        self::assertTrue($admin->isAdmin());
        self::assertSame(['ROLE_MANAGER', 'ROLE_USER'], $manager->roles);
        self::assertFalse($manager->isAdmin());
        self::assertTrue($manager->hasRole('ROLE_USER'));
        self::assertSame(['ROLE_USER'], $user->roles);
        self::assertFalse($user->isAdmin());
    }

    public function testAdminRoleDoesNotGrantDepartments(): void
    {
        $admin = SecurityContext::create(self::USER, 'a@empresa.es', Role::Admin, [self::D1]);

        self::assertFalse($admin->hasDepartment(self::D2));
        self::assertSame([self::D1], $admin->authorizedDepartmentIds());
    }

    public function testIsUser(): void
    {
        $context = SecurityContext::create(self::USER, 'a@empresa.es', Role::User, []);

        self::assertTrue($context->isUser(strtoupper(self::USER)));
        self::assertFalse($context->isUser(self::D1));
    }

    public function testRejectsInvalidDepartmentId(): void
    {
        $this->expectException(InvalidUuid::class);

        SecurityContext::create(self::USER, 'a@empresa.es', Role::User, ['no-es-uuid']);
    }

    public function testRejectsInvalidIdentity(): void
    {
        $this->expectException(InvalidEmail::class);

        SecurityContext::create(self::USER, 'sin-arroba', Role::User, []);
    }
}
