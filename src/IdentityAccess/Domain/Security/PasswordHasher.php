<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Security;

use App\IdentityAccess\Domain\User\HashedPassword;
use App\IdentityAccess\Domain\User\PlainPassword;

interface PasswordHasher
{
    public function hash(PlainPassword $password): HashedPassword;
}
