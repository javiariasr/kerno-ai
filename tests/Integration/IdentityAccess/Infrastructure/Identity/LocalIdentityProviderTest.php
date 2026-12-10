<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Infrastructure\Identity;

use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Infrastructure\Identity\LocalIdentityProvider;
use App\IdentityAccess\Infrastructure\Persistence\Doctrine\DoctrineUserRepository;
use App\Tests\Integration\IdentityAccess\IdentityAccessKernelTestCase;

final class LocalIdentityProviderTest extends IdentityAccessKernelTestCase
{
    public function testFindsLocalUsersByEmail(): void
    {
        $users = new DoctrineUserRepository($this->entityManager);
        $users->save(self::user('019b0a3c-0000-7000-8000-0000000000a1', 'ana@empresa.es', []));
        $this->flushAndClear();

        $provider = new LocalIdentityProvider($users);

        self::assertSame('ana@empresa.es', $provider->findByEmail(new Email(' Ana@Empresa.es'))?->email()->value);
        self::assertNull($provider->findByEmail(new Email('nadie@empresa.es')));
    }
}
