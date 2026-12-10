<?php

declare(strict_types=1);

namespace App\Tests\Functional\IdentityAccess;

use App\IdentityAccess\Application\Department\Command\DeactivateDepartment;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\IdentityAccess\Application\User\Command\ResetUserPassword;
use App\IdentityAccess\Application\User\Command\UpdateUserProfile;
use App\Shared\Application\Bus\Command;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Lo que cambia un administrador surte efecto en la siguiente petición del
 * usuario, sin esperar a que cierre sesión.
 */
final class SessionRefreshTest extends SecurityWebTestCase
{
    #[DataProvider('changesThatEndTheSession')]
    public function testSessionEndsOnTheNextRequest(Command $change): void
    {
        $this->logIn('ana@empresa.es', self::PASSWORD);
        $this->client->request('GET', '/cuenta');
        self::assertResponseIsSuccessful();

        $this->dispatch($change);
        $this->client->request('GET', '/cuenta');

        self::assertRedirectsToLogin($this->client);
    }

    /**
     * @return iterable<string, array{Command}>
     */
    public static function changesThatEndTheSession(): iterable
    {
        yield 'usuario desactivado' => [new DeactivateUser(self::admin(), self::ANA)];
        yield 'cambio de rol' => [new UpdateUserProfile(self::admin(), self::ANA, 'Ana', 'ROLE_MANAGER')];
        yield 'contraseña restablecida' => [new ResetUserPassword(self::admin(), self::ANA, 'otra-contraseña-larga')];
    }

    public function testDepartmentChangesApplyWithoutEndingTheSession(): void
    {
        $this->logIn('ana@empresa.es', self::PASSWORD);
        $crawler = $this->client->request('GET', '/cuenta');
        self::assertSame([self::COM], $crawler->filter('[data-test="department"]')->each(static fn ($n): string => $n->text()));

        $this->dispatch(new ReassignUserDepartments(self::admin(), self::ANA, [self::DIR, self::COM]));
        $crawler = $this->client->request('GET', '/cuenta');
        self::assertResponseIsSuccessful();
        self::assertSame([self::DIR, self::COM], $crawler->filter('[data-test="department"]')->each(static fn ($n): string => $n->text()));

        $this->dispatch(new DeactivateDepartment(self::admin(), self::COM));
        $crawler = $this->client->request('GET', '/cuenta');
        self::assertResponseIsSuccessful();
        self::assertSame([self::DIR], $crawler->filter('[data-test="department"]')->each(static fn ($n): string => $n->text()));
    }
}
