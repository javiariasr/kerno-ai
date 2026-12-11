<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

/**
 * Mensaje síncrono (ingestion.bus) que envía el listener de fallos cuando un
 * ImportRemoteFile agota sus reintentos. detail ya está saneado.
 */
final readonly class MarkRemoteImportFailed
{
    public function __construct(
        public string $trackedFileId,
        public string $detail,
    ) {
    }
}
