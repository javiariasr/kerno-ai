<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui;

use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\FailureReason;

/**
 * Textos de la interfaz para los valores del dominio.
 */
final class DocumentLabels
{
    public static function status(DocumentStatus $status): string
    {
        return match ($status) {
            DocumentStatus::Pending => 'En cola',
            DocumentStatus::Extracting => 'Extrayendo texto',
            DocumentStatus::Embedding => 'Generando embeddings',
            DocumentStatus::Indexed => 'Indexado',
            DocumentStatus::Failed => 'Error',
            DocumentStatus::Deleted => 'Borrado',
        };
    }

    public static function failure(?string $reason): string
    {
        return match (null === $reason ? null : FailureReason::tryFrom($reason)) {
            FailureReason::UnsupportedFormat => 'El contenido no es de un formato admitido.',
            FailureReason::ExtractionFailed => 'No se pudo extraer el texto (archivo dañado, protegido o no admitido).',
            FailureReason::EmptyContent => 'El documento no contiene texto ni tablas que indexar.',
            FailureReason::EmbeddingFailed => 'El modelo de embeddings rechazó el contenido.',
            FailureReason::UploaderNotAuthorized => 'Quien lo subió ya no tiene acceso a este departamento.',
            FailureReason::Timeout => 'El procesamiento tardó demasiado en todos los intentos.',
            FailureReason::ServiceUnavailable => 'Los servicios de procesamiento no respondieron en ningún intento.',
            null => 'Error desconocido.',
        };
    }

    public static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 * 1024 => \sprintf('%s MB', number_format($bytes / 1024 / 1024, 1, ',', '.')),
            $bytes >= 1024 => \sprintf('%s KB', number_format($bytes / 1024, 0, ',', '.')),
            default => \sprintf('%d B', $bytes),
        };
    }
}
