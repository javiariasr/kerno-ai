<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

final readonly class DepartmentCreated implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $departmentId,
        public string $code,
        public string $name,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
