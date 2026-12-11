<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Reintento de un documento fallido o reprocesado de uno indexado.
 */
final readonly class ReprocessDocument implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $documentId,
    ) {
    }
}
