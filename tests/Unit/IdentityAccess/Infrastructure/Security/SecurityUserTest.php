<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\HashedPassword;
use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Domain\User\User;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Infrastructure\Security\SecurityUser;
use PHPUnit\Framework\TestCase;

final class SecurityUserTest extends TestCase
{
    private const string HASH = '$2y$04$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234';

    public function testExposesIdentityAndExpandedRoles(): void
    {
        $user = SecurityUser::fromUser(self::user(Role::Admin));

        self::assertSame('ana@empresa.es', $user->getUserIdentifier());
        self::assertSame('019b0a3c-0000-7000-8000-0000000000a1', $user->id());
        self::assertSame(['ROLE_ADMIN', 'ROLE_MANAGER', 'ROLE_USER'], $user->getRoles());
        self::assertSame(self::HASH, $user->getPassword());
        self::assertTrue($user->isActive());
    }

    public function testEqualWhenNothingRelevantChanged(): void
    {
        $domainUser = self::user(Role::User);
        $domainUser->rename('Otro nombre', new \DateTimeImmutable());

        self::assertTrue(SecurityUser::fromUser(self::user(Role::User))->isEqualTo(SecurityUser::fromUser($domainUser)));
    }

    public function testNotEqualWhenRoleStatusOrPasswordChanges(): void
    {
        $original = SecurityUser::fromUser(self::user(Role::User));

        $roleChanged = self::user(Role::User);
        $roleChanged->changeRole(Role::Manager, new \DateTimeImmutable());
        $deactivated = self::user(Role::User);
        $deactivated->deactivate(new \DateTimeImmutable());
        $passwordChanged = self::user(Role::User);
        $passwordChanged->changePassword(new HashedPassword('$2y$04$otrohashotrohashotrohOTROHASHOTROHASHOTROHASHOTROHASH0'), new \DateTimeImmutable());

        self::assertFalse($original->isEqualTo(SecurityUser::fromUser($roleChanged)));
        self::assertFalse($original->isEqualTo(SecurityUser::fromUser($deactivated)));
        self::assertFalse($original->isEqualTo(SecurityUser::fromUser($passwordChanged)));
    }

    public function testSessionStoresPasswordFingerprintInsteadOfHash(): void
    {
        $user = SecurityUser::fromUser(self::user(Role::User));

        $serialized = serialize($user);
        self::assertStringNotContainsString(self::HASH, $serialized);

        $fromSession = unserialize($serialized);
        self::assertInstanceOf(SecurityUser::class, $fromSession);
        self::assertSame(hash('crc32c', self::HASH), $fromSession->getPassword());
        self::assertTrue($fromSession->isEqualTo(SecurityUser::fromUser(self::user(Role::User))), 'La huella coincide con el hash recargado.');

        $changed = self::user(Role::User);
        $changed->changePassword(new HashedPassword('otro-hash'), new \DateTimeImmutable());
        self::assertFalse($fromSession->isEqualTo(SecurityUser::fromUser($changed)));
    }

    private static function user(Role $role): User
    {
        return User::register(
            new UserId('019b0a3c-0000-7000-8000-0000000000a1'),
            new Email('ana@empresa.es'),
            'Ana',
            $role,
            new HashedPassword(self::HASH),
            [],
            new \DateTimeImmutable('2026-12-10 09:00:00'),
        );
    }
}
