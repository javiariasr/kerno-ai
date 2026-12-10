<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Security\Exception;

use App\IdentityAccess\Application\Security\SecurityContext;

final class AccessDenied extends \RuntimeException
{
    public static function adminRequired(SecurityContext $actor): self
    {
        return new self(\sprintf('El usuario %s no tiene ROLE_ADMIN.', $actor->email));
    }

    public static function ownAccount(string $operation): self
    {
        return new self(\sprintf('Un administrador no puede %s su propia cuenta.', $operation));
    }
}
