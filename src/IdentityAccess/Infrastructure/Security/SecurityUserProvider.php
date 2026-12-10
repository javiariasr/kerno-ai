<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Domain\Identity\IdentityProviderInterface;
use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\Exception\InvalidEmail;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * @implements UserProviderInterface<SecurityUser>
 */
final readonly class SecurityUserProvider implements UserProviderInterface
{
    public function __construct(
        private IdentityProviderInterface $identities,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): SecurityUser
    {
        try {
            $email = new Email($identifier);
        } catch (InvalidEmail) {
            throw self::notFound($identifier);
        }

        $user = $this->identities->findByEmail($email) ?? throw self::notFound($identifier);

        return SecurityUser::fromUser($user);
    }

    /**
     * Se llama en cada petición con sesión. El usuario se recarga siempre
     * desde la base de datos; si ya no existe, la sesión se cierra.
     */
    public function refreshUser(UserInterface $user): SecurityUser
    {
        if (!$user instanceof SecurityUser) {
            throw new UnsupportedUserException(\sprintf('Usuario no soportado: %s.', $user::class));
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return SecurityUser::class === $class;
    }

    private static function notFound(string $identifier): UserNotFoundException
    {
        $exception = new UserNotFoundException();
        $exception->setUserIdentifier($identifier);

        return $exception;
    }
}
