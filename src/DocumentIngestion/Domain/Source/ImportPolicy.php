<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\Document;

/**
 * Decide con los metadatos del listado, sin descargar, si un archivo remoto
 * se puede importar (D11, D21). Los límites que solo se conocen al descargar
 * (el tamaño de una exportación, el formato real del contenido) los aplica
 * la importación.
 */
final class ImportPolicy
{
    public static function classify(RemoteFile $file): ?ImportSkip
    {
        if ($file->isShortcut) {
            return new ImportSkip(TrackedFileStatus::SkippedUnsupported, 'Los accesos directos no se importan.');
        }

        if (null === $file->expectedFormat()) {
            return new ImportSkip(TrackedFileStatus::SkippedUnsupported, \sprintf('El tipo %s no es un formato admitido.', $file->mimeType));
        }

        if (!$file->isExport() && null !== $file->sizeBytes) {
            if (0 === $file->sizeBytes) {
                return new ImportSkip(TrackedFileStatus::SkippedUnsupported, 'El archivo está vacío.');
            }
            if ($file->sizeBytes > Document::MAX_SIZE_BYTES) {
                return new ImportSkip(TrackedFileStatus::SkippedTooLarge, \sprintf('El archivo ocupa %d bytes; el máximo es %d.', $file->sizeBytes, Document::MAX_SIZE_BYTES));
            }
        }

        return null;
    }
}
