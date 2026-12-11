<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Resultado de comprobar las credenciales: status es active o invalid.
 */
final readonly class SourceConnectionVerified implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $connectionId,
        public string $status,
        public ?string $error,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
