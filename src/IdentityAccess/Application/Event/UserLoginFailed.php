<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Event;

use App\Shared\Application\Bus\Event;

/**
 * Intento de inicio de sesión fallido. No hay actor autenticado: solo el
 * identificador que se intentó usar, tal cual se escribió.
 */
final readonly class UserLoginFailed implements Event
{
    public function __construct(
        public string $attemptedIdentifier,
        public string $reason,
        public ?string $clientIp,
        public ?string $userAgent,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
