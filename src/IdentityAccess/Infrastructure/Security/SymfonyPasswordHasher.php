<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Domain\Security\PasswordHasher;
use App\IdentityAccess\Domain\User\HashedPassword;
use App\IdentityAccess\Domain\User\PlainPassword;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

/**
 * Usa el hasher configurado en security.yaml para los usuarios con
 * contraseña, el mismo que verificará el login.
 */
final readonly class SymfonyPasswordHasher implements PasswordHasher
{
    public function __construct(
        private PasswordHasherFactoryInterface $hasherFactory,
    ) {
    }

    public function hash(PlainPassword $password): HashedPassword
    {
        return new HashedPassword(
            $this->hasherFactory->getPasswordHasher(PasswordAuthenticatedUserInterface::class)->hash($password->value),
        );
    }
}
