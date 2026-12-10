<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Inicio de sesión correcto. user es el contexto del propio usuario en ese
 * momento: sus departamentos quedan como snapshot en la auditoría.
 */
final readonly class UserLoggedIn implements Event
{
    public function __construct(
        public SecurityContext $user,
        public ?string $clientIp,
        public ?string $userAgent,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
