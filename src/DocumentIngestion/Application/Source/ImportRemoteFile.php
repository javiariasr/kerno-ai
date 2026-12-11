<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

/**
 * Mensaje asíncrono (ingestion.bus) que descarga e importa un archivo
 * seguido en estado pending (D23). exportFormat es el formato al que el
 * adaptador exporta un archivo nativo del proveedor, que el archivo seguido
 * no guarda; syncRunId y trigger identifican el escaneo que lo envió.
 */
final readonly class ImportRemoteFile
{
    public function __construct(
        public string $trackedFileId,
        public string $syncRunId,
        public string $trigger,
        public ?string $exportFormat = null,
    ) {
    }
}
