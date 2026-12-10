<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Identity;

use App\IdentityAccess\Domain\Identity\IdentityProviderInterface;
use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\User;
use App\IdentityAccess\Domain\User\UserRepository;

/**
 * Identidades gestionadas en la propia aplicación (tabla users).
 */
final readonly class LocalIdentityProvider implements IdentityProviderInterface
{
    public function __construct(
        private UserRepository $users,
    ) {
    }

    public function findByEmail(Email $email): ?User
    {
        return $this->users->ofEmail($email);
    }
}
