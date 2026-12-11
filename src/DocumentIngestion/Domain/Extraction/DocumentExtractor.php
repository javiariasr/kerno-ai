<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Extraction;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractorUnavailable;
use App\DocumentIngestion\Domain\Storage\StorageKey;

interface DocumentExtractor
{
    /**
     * @throws ExtractionFailed     el archivo no se puede convertir: reintentar no sirve
     * @throws ExtractorUnavailable el servicio no responde o tarda demasiado: se reintenta
     */
    public function extract(StorageKey $original, DocumentFormat $format, FileName $fileName): ExtractedDocument;
}
