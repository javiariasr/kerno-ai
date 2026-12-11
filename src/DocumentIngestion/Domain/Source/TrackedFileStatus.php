<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

/**
 * Estado de un archivo remoto dentro de una vinculación.
 *
 * - pending: nuevo, modificado o pendiente de reintento; su importación está
 *   en cola.
 * - tracked: importado; documentId apunta a su documento.
 * - duplicate: su contenido ya existe en otro documento del departamento
 *   (D9); se vuelve a evaluar si cambia o si el otro documento se borra.
 * - skipped_*: no se importa (D21); se vuelve a evaluar si cambia.
 * - import_failed: la descarga o el registro fallaron tras los reintentos; se
 *   reintenta en el siguiente escaneo.
 */
enum TrackedFileStatus: string
{
    case Pending = 'pending';
    case Tracked = 'tracked';
    case Duplicate = 'duplicate';
    case SkippedUnsupported = 'skipped_unsupported';
    case SkippedTooLarge = 'skipped_too_large';
    case SkippedExportTooLarge = 'skipped_export_too_large';
    case ImportFailed = 'import_failed';

    public function isSkipped(): bool
    {
        return match ($this) {
            self::SkippedUnsupported, self::SkippedTooLarge, self::SkippedExportTooLarge => true,
            default => false,
        };
    }
}
