<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

final readonly class UserRoleChanged implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $userId,
        public string $previousRole,
        public string $newRole,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
