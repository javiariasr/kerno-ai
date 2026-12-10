<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

final readonly class UserReactivated implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $userId,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
