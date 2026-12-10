<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextFactory;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Contexto del usuario de la petición HTTP en curso. Se construye una vez por
 * petición y se descarta en reset(): en modo worker de FrankenPHP el servicio
 * sobrevive entre peticiones y, sin reset, el contexto de un usuario pasaría
 * a la petición siguiente.
 */
final class CurrentSecurityContextProvider implements SecurityContextProvider, ResetInterface
{
    private ?SecurityContext $current = null;

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly SecurityContextFactory $factory,
    ) {
    }

    public function current(): SecurityContext
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof SecurityUser) {
            throw NotAuthenticated::noSession();
        }

        if (null !== $this->current && $this->current->isUser($user->id())) {
            return $this->current;
        }

        return $this->current = $this->factory->forUser($user->id());
    }

    public function forUser(string $userId): SecurityContext
    {
        return $this->factory->forUser($userId);
    }

    public function reset(): void
    {
        $this->current = null;
    }
}
