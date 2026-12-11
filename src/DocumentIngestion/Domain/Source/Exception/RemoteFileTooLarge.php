<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\RemoteId;

/**
 * La descarga superó el límite. isExport distingue el límite de exportación
 * del proveedor (skipped_export_too_large) del límite propio (D11).
 */
final class RemoteFileTooLarge extends \RuntimeException
{
    private function __construct(
        string $message,
        public readonly bool $isExport,
    ) {
        parent::__construct($message);
    }

    public static function download(RemoteId $id, int $maxBytes): self
    {
        return new self(\sprintf('El archivo remoto %s supera el máximo de %d bytes.', $id, $maxBytes), false);
    }

    public static function export(RemoteId $id, string $detail): self
    {
        return new self(\sprintf('El proveedor no puede exportar el archivo %s: %s', $id, $detail), true);
    }
}
