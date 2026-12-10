<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Application;

use App\IdentityAccess\Application\Department\Command\CreateDepartment;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\IdentityAccess\Domain\User\Role;
use App\Shared\Application\Bus\Command;
use App\Shared\Application\Bus\Query;
use App\Shared\Infrastructure\Bus\MessengerCommandBus;
use App\Shared\Infrastructure\Bus\MessengerQueryBus;
use App\Tests\Integration\IdentityAccess\IdentityAccessKernelTestCase;
use App\Tests\Support\EventRecorder;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Ejecuta los casos de uso a través de los buses reales (middleware
 * doctrine_transaction incluido) con la hora fijada.
 */
abstract class ApplicationTestCase extends IdentityAccessKernelTestCase
{
    use ClockSensitiveTrait;

    protected const string ADMIN_ID = '019b0a3c-0000-7000-8000-00000000ad01';
    protected const string NOW = '2026-12-10 09:00:00';
    protected const string PASSWORD = 'contraseña-larga-1';

    private MessengerCommandBus $commandBus;
    private MessengerQueryBus $queryBus;
    protected EventRecorder $events;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime(new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')));

        $container = self::getContainer();
        $commandBus = $container->get('command.bus');
        $queryBus = $container->get('query.bus');
        $events = $container->get(EventRecorder::class);
        \assert($commandBus instanceof MessageBusInterface && $queryBus instanceof MessageBusInterface && $events instanceof EventRecorder);

        $this->commandBus = new MessengerCommandBus($commandBus);
        $this->queryBus = new MessengerQueryBus($queryBus);
        $this->events = $events;
    }

    protected function dispatch(Command $command): void
    {
        $this->commandBus->dispatch($command);
    }

    /**
     * @template T
     *
     * @param Query<T> $query
     *
     * @return T
     */
    protected function ask(Query $query): mixed
    {
        return $this->queryBus->ask($query);
    }

    protected static function admin(): SecurityContext
    {
        return SecurityContext::create(self::ADMIN_ID, 'admin@empresa.es', Role::Admin, []);
    }

    protected static function manager(): SecurityContext
    {
        return SecurityContext::create('019b0a3c-0000-7000-8000-00000000ad02', 'jefa@empresa.es', Role::Manager, []);
    }

    protected static function employee(): SecurityContext
    {
        return SecurityContext::create('019b0a3c-0000-7000-8000-00000000ad03', 'empleado@empresa.es', Role::User, []);
    }

    protected function createDepartment(string $id, string $code, string $name): void
    {
        $this->dispatch(new CreateDepartment(self::admin(), $id, $code, $name));
    }

    /**
     * @param list<string> $departmentIds
     */
    protected function registerUser(string $id, string $email, array $departmentIds, string $role = 'ROLE_USER'): void
    {
        $this->dispatch(new RegisterUser(self::admin(), $id, $email, 'Nombre '.$email, $role, self::PASSWORD, $departmentIds));
    }

    protected static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));
    }
}
