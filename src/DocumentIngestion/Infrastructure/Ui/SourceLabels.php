<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui;

use App\DocumentIngestion\Domain\Source\ConnectionStatus;
use App\DocumentIngestion\Domain\Source\MappingStatus;
use App\DocumentIngestion\Domain\Source\SuspensionReason;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;

/**
 * Textos de la interfaz para las fuentes remotas y el origen de los
 * documentos.
 */
final class SourceLabels
{
    public static function documentSource(string $source): string
    {
        return match ($source) {
            'upload' => 'Subida manual',
            'google_drive' => 'Google Drive',
            'sharepoint' => 'SharePoint',
            'smb' => 'Carpeta de red',
            default => $source,
        };
    }

    /**
     * Enlace al original en el proveedor, o null si no hay uno. El id se
     * codifica: viene de la API remota.
     */
    public static function remoteUrl(string $source, ?string $externalId): ?string
    {
        if ('google_drive' !== $source || null === $externalId || '' === $externalId) {
            return null;
        }

        return 'https://drive.google.com/file/d/'.rawurlencode($externalId).'/view';
    }

    public static function folderUrl(string $folderId): string
    {
        return 'https://drive.google.com/drive/folders/'.rawurlencode($folderId);
    }

    public static function connectionStatus(ConnectionStatus $status): string
    {
        return match ($status) {
            ConnectionStatus::Active => 'Activa',
            ConnectionStatus::Invalid => 'Credenciales no válidas',
        };
    }

    public static function mappingStatus(MappingStatus $status): string
    {
        return match ($status) {
            MappingStatus::Active => 'Activa',
            MappingStatus::Paused => 'En pausa',
            MappingStatus::Suspended => 'Suspendida',
        };
    }

    public static function suspensionReason(?SuspensionReason $reason): string
    {
        return match ($reason) {
            SuspensionReason::OwnerNotAuthorized => 'El propietario ya no puede gestionar el departamento. Otro responsable debe asumirla.',
            null => '',
        };
    }

    public static function syncStatus(?SyncRunStatus $status): string
    {
        return match ($status) {
            SyncRunStatus::Queued => 'En cola',
            SyncRunStatus::Running => 'Sincronizando',
            SyncRunStatus::Succeeded => 'Correcta',
            SyncRunStatus::Failed => 'Con error',
            null => 'Nunca',
        };
    }

    public static function trigger(SyncTrigger $trigger): string
    {
        return match ($trigger) {
            SyncTrigger::Scheduled => 'programada',
            SyncTrigger::Manual => 'manual',
            SyncTrigger::Cli => 'consola',
        };
    }

    public static function trackedStatus(TrackedFileStatus $status): string
    {
        return match ($status) {
            TrackedFileStatus::Pending => 'Importación en cola',
            TrackedFileStatus::Tracked => 'Importado',
            TrackedFileStatus::Duplicate => 'Duplicado',
            TrackedFileStatus::SkippedUnsupported => 'Omitido: formato no admitido',
            TrackedFileStatus::SkippedTooLarge => 'Omitido: demasiado grande',
            TrackedFileStatus::SkippedExportTooLarge => 'Omitido: exportación demasiado grande',
            TrackedFileStatus::ImportFailed => 'Error al importar',
        };
    }
}
