<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Borra la vinculación, sus archivos seguidos y los documentos importados
 * desde ella, con sus fragmentos y archivos (D26).
 */
final readonly class UnlinkFolder implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $mappingId,
    ) {
    }
}
