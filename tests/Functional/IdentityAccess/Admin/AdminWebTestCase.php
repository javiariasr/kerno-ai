<?php

declare(strict_types=1);

namespace App\Tests\Functional\IdentityAccess\Admin;

use App\IdentityAccess\Application\Department\Command\CreateDepartment;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\IdentityAccess\Application\User\Query\GetUser;
use App\IdentityAccess\Application\User\View\UserView;
use App\Shared\Infrastructure\Bus\MessengerQueryBus;
use App\Tests\Functional\IdentityAccess\SecurityWebTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * Datos de partida: DIR, COM y TAL (Taller); Ana (ROLE_USER, COM), Marta
 * (ROLE_MANAGER, DIR) y un administrador real con el mismo id y email que
 * el contexto admin() de la clase base.
 */
abstract class AdminWebTestCase extends SecurityWebTestCase
{
    use InteractsWithLiveComponents;

    protected const string ADMIN = '019b0a3c-0000-7000-8000-00000000ad01';
    protected const string MARTA = '019b0a3c-0000-7000-8000-0000000000a2';
    protected const string TAL = '019b0a3c-0000-7000-8000-0000000000d3';

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatch(new CreateDepartment(self::admin(), self::TAL, 'TAL', 'Taller'));
        $this->dispatch(new RegisterUser(self::admin(), self::ADMIN, 'admin@empresa.es', 'Administración', 'ROLE_ADMIN', self::PASSWORD, [self::DIR]));
        $this->dispatch(new RegisterUser(self::admin(), self::MARTA, 'marta@empresa.es', 'Marta', 'ROLE_MANAGER', self::PASSWORD, [self::DIR]));
    }

    protected function logInAsAdmin(): void
    {
        $this->logIn('admin@empresa.es', self::PASSWORD);
        self::assertResponseRedirects();
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function liveComponent(string $name, array $data = []): TestLiveComponent
    {
        return $this->createLiveComponent($name, $data, $this->client);
    }

    protected function userView(string $userId): UserView
    {
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);

        return (new MessengerQueryBus($bus))->ask(new GetUser(self::admin(), $userId));
    }

    protected function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }

    /**
     * @return list<string> códigos de los departamentos del usuario, ordenados
     */
    protected function departmentCodesOf(string $userId): array
    {
        return array_map(static fn ($d): string => $d->code, $this->userView($userId)->departments);
    }
}
