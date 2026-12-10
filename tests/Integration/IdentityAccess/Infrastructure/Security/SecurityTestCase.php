<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Infrastructure\Security\SecurityUserProvider;
use App\Tests\Integration\IdentityAccess\Application\ApplicationTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Datos comunes: COM y DIR activos, TALLER desactivado; Ana (ROLE_USER, COM),
 * Rosa (ROLE_ADMIN sin departamentos) y Pablo (ROLE_ADMIN, DIR).
 */
abstract class SecurityTestCase extends ApplicationTestCase
{
    protected const string DIR = '019b0a3c-0000-7000-8000-0000000000d1';
    protected const string COM = '019b0a3c-0000-7000-8000-0000000000d2';
    protected const string TALLER = '019b0a3c-0000-7000-8000-0000000000d3';
    protected const string ANA = '019b0a3c-0000-7000-8000-0000000000a1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createDepartment(self::DIR, 'DIR', 'Dirección');
        $this->createDepartment(self::COM, 'COM', 'Comercial');
        $this->createDepartment(self::TALLER, 'TALLER', 'Taller');
        $this->registerUser(self::ANA, 'ana@empresa.es', [self::COM, self::TALLER]);
        $this->registerUser('019b0a3c-0000-7000-8000-0000000000a2', 'rosa@empresa.es', [], 'ROLE_ADMIN');
        $this->registerUser('019b0a3c-0000-7000-8000-0000000000a3', 'pablo@empresa.es', [self::DIR], 'ROLE_ADMIN');
        $this->dispatch(new \App\IdentityAccess\Application\Department\Command\DeactivateDepartment(self::admin(), self::TALLER));
        $this->events->clear();
    }

    protected function logInAs(string $email): void
    {
        $provider = self::getContainer()->get(SecurityUserProvider::class);
        $tokenStorage = self::getContainer()->get('security.token_storage');
        \assert($provider instanceof SecurityUserProvider && $tokenStorage instanceof TokenStorageInterface);

        $user = $provider->loadUserByIdentifier($email);
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
