<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Deja de sincronizar la carpeta y conserva los documentos ya importados (D26).
 */
final readonly class PauseMapping implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $mappingId,
    ) {
    }
}
