<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User;

use App\IdentityAccess\Application\User\View\UserPage;
use App\IdentityAccess\Application\User\View\UserSecurityProfile;
use App\IdentityAccess\Application\User\View\UserView;

/**
 * Lecturas para pantallas y para la construcción del SecurityContext, sin
 * cargar agregados.
 */
interface UserReadModel
{
    /**
     * Ordenados por nombre y email.
     */
    public function search(UserSearchCriteria $criteria): UserPage;

    public function byId(string $userId): ?UserView;

    public function securityProfileOf(string $userId): ?UserSecurityProfile;
}
