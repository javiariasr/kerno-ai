<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\DocumentSource;

/**
 * Proveedores de almacenamiento remoto con conector. Cada uno corresponde a
 * un origen de documento.
 */
enum SourceProvider: string
{
    case GoogleDrive = 'google_drive';

    public function documentSource(): DocumentSource
    {
        return match ($this) {
            self::GoogleDrive => DocumentSource::GoogleDrive,
        };
    }
}
