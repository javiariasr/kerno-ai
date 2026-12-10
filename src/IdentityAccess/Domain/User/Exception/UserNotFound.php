<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User\Exception;

use App\IdentityAccess\Domain\User\UserId;

final class UserNotFound extends \DomainException
{
    public static function withId(UserId $id): self
    {
        return new self(\sprintf('No existe el usuario %s.', $id));
    }
}
