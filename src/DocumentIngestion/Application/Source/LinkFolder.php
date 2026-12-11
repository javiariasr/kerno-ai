<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Vincula una carpeta remota con un departamento del responsable. folderId
 * es el id ya extraído de la URL o el id pegado (D27).
 */
final readonly class LinkFolder implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $mappingId,
        public string $connectionId,
        public string $departmentId,
        public string $folderId,
    ) {
    }
}
