<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Identity;

use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\User;

/**
 * Origen de las identidades que pueden iniciar sesión. En el Hito 1 la
 * implementación es local (tabla users); en el Hito 5 un adaptador LDAP/AD
 * podrá resolver y sincronizar usuarios sin cambiar el dominio.
 */
interface IdentityProviderInterface
{
    public function findByEmail(Email $email): ?User;
}
