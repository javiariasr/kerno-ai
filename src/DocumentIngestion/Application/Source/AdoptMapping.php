<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Otro responsable del departamento pasa a ser el propietario (D13): la
 * vinculación se sincroniza en su nombre y, si estaba suspendida, se reactiva.
 */
final readonly class AdoptMapping implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $mappingId,
    ) {
    }
}
