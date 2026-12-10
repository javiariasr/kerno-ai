<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\IdentityAccess\Infrastructure\Security\CurrentSecurityContextProvider;
use App\IdentityAccess\Infrastructure\Security\SecurityContextValueResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Contracts\Service\ResetInterface;

final class CurrentSecurityContextProviderTest extends SecurityTestCase
{
    private CurrentSecurityContextProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $provider = self::getContainer()->get(SecurityContextProvider::class);
        \assert($provider instanceof CurrentSecurityContextProvider);
        $this->provider = $provider;
    }

    public function testWithoutSessionThereIsNoContext(): void
    {
        $this->expectException(NotAuthenticated::class);

        $this->provider->current();
    }

    public function testBuildsTheContextOfTheLoggedUserOncePerRequest(): void
    {
        $this->logInAs('ana@empresa.es');

        $context = $this->provider->current();
        self::assertSame(self::ANA, $context->userId);
        self::assertSame([self::COM], $context->departmentIds, 'TALLER está desactivado.');
        self::assertSame($context, $this->provider->current(), 'Misma instancia durante la petición.');

        $this->dispatch(new ReassignUserDepartments(self::admin(), self::ANA, [self::DIR]));
        self::assertSame([self::COM], $this->provider->current()->departmentIds, 'Dentro de la petición se mantiene.');

        $this->provider->reset();
        self::assertSame([self::DIR], $this->provider->current()->departmentIds, 'La siguiente petición lo lee de nuevo.');
    }

    public function testDoesNotLeakTheContextToAnotherUser(): void
    {
        $this->logInAs('ana@empresa.es');
        $this->provider->current();

        $this->logInAs('pablo@empresa.es');

        self::assertSame('pablo@empresa.es', $this->provider->current()->email);
    }

    public function testResetIsRegisteredForTheWorker(): void
    {
        $resetter = self::getContainer()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $this->logInAs('ana@empresa.es');
        $first = $this->provider->current();

        $resetter->reset();
        $this->logInAs('ana@empresa.es');

        self::assertNotSame($first, $this->provider->current());
    }

    public function testForUserReadsFreshState(): void
    {
        self::assertSame([self::DIR], $this->provider->forUser('019b0a3c-0000-7000-8000-0000000000a3')->departmentIds);
    }

    public function testValueResolverInjectsTheContext(): void
    {
        $resolver = self::getContainer()->get(SecurityContextValueResolver::class);
        \assert($resolver instanceof SecurityContextValueResolver);
        $argument = new ArgumentMetadata('context', SecurityContext::class, false, false, null);
        $nullable = new ArgumentMetadata('context', SecurityContext::class, false, false, null, true);
        $other = new ArgumentMetadata('id', 'string', false, false, null);

        self::assertSame([], $resolver->resolve(new Request(), $other));
        self::assertSame([null], $resolver->resolve(new Request(), $nullable));

        $this->logInAs('ana@empresa.es');
        $resolved = [...$resolver->resolve(new Request(), $argument)];
        self::assertCount(1, $resolved);
        self::assertInstanceOf(SecurityContext::class, $resolved[0]);
        self::assertSame(self::ANA, $resolved[0]->userId);
    }

    public function testValueResolverFailsWithoutSession(): void
    {
        $resolver = self::getContainer()->get(SecurityContextValueResolver::class);
        \assert($resolver instanceof SecurityContextValueResolver);

        $this->expectException(NotAuthenticated::class);

        $resolver->resolve(new Request(), new ArgumentMetadata('context', SecurityContext::class, false, false, null));
    }
}
