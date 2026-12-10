<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

final readonly class UpdateUserProfile implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $userId,
        public string $fullName,
        public string $role,
    ) {
    }
}
