<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Pone en cola un escaneo de la vinculación. trigger es un SyncTrigger:
 * manual exige el actor (un responsable del departamento); scheduled y cli
 * no llevan actor. syncRunId lo genera quien despacha el comando.
 */
final readonly class RequestSourceSync implements Command
{
    public function __construct(
        public string $mappingId,
        public string $syncRunId,
        public string $trigger,
        public ?SecurityContext $actor = null,
    ) {
    }
}
