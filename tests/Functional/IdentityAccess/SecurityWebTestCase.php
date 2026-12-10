<?php

declare(strict_types=1);

namespace App\Tests\Functional\IdentityAccess;

use App\IdentityAccess\Application\Department\Command\CreateDepartment;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\IdentityAccess\Domain\User\Role;
use App\Shared\Application\Bus\Command;
use App\Shared\Infrastructure\Bus\MessengerCommandBus;
use App\Tests\Support\EventRecorder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\CacheInterface;

abstract class SecurityWebTestCase extends WebTestCase
{
    protected const string PASSWORD = 'contraseña-larga-1';
    protected const string ANA = '019b0a3c-0000-7000-8000-0000000000a1';
    protected const string DIR = '019b0a3c-0000-7000-8000-0000000000d1';
    protected const string COM = '019b0a3c-0000-7000-8000-0000000000d2';

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Los contadores de login_throttling viven en una caché en disco:
        // sin vaciarla, los fallos de un test bloquearían al siguiente.
        $rateLimiterCache = self::getContainer()->get('cache.rate_limiter');
        \assert($rateLimiterCache instanceof CacheInterface && method_exists($rateLimiterCache, 'clear'));
        $rateLimiterCache->clear();

        $this->dispatch(new CreateDepartment(self::admin(), self::DIR, 'DIR', 'Dirección'));
        $this->dispatch(new CreateDepartment(self::admin(), self::COM, 'COM', 'Comercial'));
        $this->dispatch(new RegisterUser(self::admin(), self::ANA, 'ana@empresa.es', 'Ana', 'ROLE_USER', self::PASSWORD, [self::COM]));
    }

    protected function dispatch(Command $command): void
    {
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        (new MessengerCommandBus($bus))->dispatch($command);
    }

    protected function logIn(string $email, string $password): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Entrar', ['email' => $email, 'password' => $password]);
    }

    /**
     * Eventos publicados durante la última petición (cada petición usa un
     * kernel nuevo).
     */
    protected function events(): EventRecorder
    {
        $recorder = $this->client->getContainer()->get(EventRecorder::class);
        \assert($recorder instanceof EventRecorder);

        return $recorder;
    }

    protected static function admin(): SecurityContext
    {
        return SecurityContext::create('019b0a3c-0000-7000-8000-00000000ad01', 'admin@empresa.es', Role::Admin, []);
    }

    protected static function assertRedirectsToLogin(KernelBrowser $client): void
    {
        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $client->getResponse()->headers->get('Location'));
    }
}
