<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

/**
 * Mensaje asíncrono (ingestion.bus) que escanea una vinculación: el de la
 * ejecución en cola que creó RequestSourceSync.
 */
final readonly class SyncFolderBinding
{
    public function __construct(
        public string $syncRunId,
    ) {
    }
}
