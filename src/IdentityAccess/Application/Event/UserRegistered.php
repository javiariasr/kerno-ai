<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

final readonly class UserRegistered implements Event
{
    /**
     * @param ?SecurityContext $actor        null si el alta la hizo el sistema (kerno:identity:create-admin)
     * @param list<string>     $departmentIds
     */
    public function __construct(
        public ?SecurityContext $actor,
        public string $userId,
        public string $email,
        public string $fullName,
        public string $role,
        public array $departmentIds,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
