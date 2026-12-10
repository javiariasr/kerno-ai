<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Security;

use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\User\UserReadModel;
use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Domain\User\UserId;
use App\Shared\Domain\Exception\InvalidUuid;

/**
 * Construye el SecurityContext a partir del estado actual en base de datos,
 * sin caché: una reasignación o desactivación se aplica en la siguiente
 * llamada. Lo usan las implementaciones de SecurityContextProvider.
 */
final readonly class SecurityContextFactory
{
    public function __construct(
        private UserReadModel $users,
    ) {
    }

    /**
     * @throws NotAuthenticated
     */
    public function forUser(string $userId): SecurityContext
    {
        try {
            $id = new UserId($userId);
        } catch (InvalidUuid) {
            throw NotAuthenticated::unknownUser($userId);
        }

        $profile = $this->users->securityProfileOf($id->value);
        if (null === $profile) {
            throw NotAuthenticated::unknownUser($id->value);
        }
        if (!$profile->active) {
            throw NotAuthenticated::inactiveUser($id->value);
        }

        return SecurityContext::create(
            $profile->userId,
            $profile->email,
            Role::from($profile->role),
            $profile->activeDepartmentIds,
        );
    }
}
