<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Nunca lleva las credenciales: solo el email de la cuenta de servicio.
 */
final readonly class SourceConnectionRegistered implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $connectionId,
        public string $provider,
        public string $name,
        public string $principalEmail,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
