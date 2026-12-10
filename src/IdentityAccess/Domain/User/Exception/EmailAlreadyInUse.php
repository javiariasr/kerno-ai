<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User\Exception;

use App\IdentityAccess\Domain\User\Email;

final class EmailAlreadyInUse extends \DomainException
{
    public static function withEmail(Email $email): self
    {
        return new self(\sprintf('Ya existe un usuario con el email %s.', $email));
    }
}
