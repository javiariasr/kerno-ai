<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ui;

use App\KnowledgeRetrieval\Application\Chat\SourceView;
use App\KnowledgeRetrieval\Domain\Completion\ChatFailure;

final class ChatLabels
{
    public static function failure(ChatFailure $reason): string
    {
        return match ($reason) {
            ChatFailure::Unreachable => 'El servicio de IA no responde.',
            ChatFailure::TimedOut => 'El servicio de IA está tardando demasiado.',
            ChatFailure::ModelNotInstalled => 'El modelo de IA no está instalado. Avisa a un administrador.',
            ChatFailure::Rejected => 'La pregunta no cabe en el modelo junto con la documentación. Prueba con una más corta.',
            ChatFailure::BrokenStream => 'La respuesta se ha cortado antes de terminar.',
        };
    }

    public static function sourceType(string $type): string
    {
        return match ($type) {
            'upload' => 'Subida manual',
            'google_drive' => 'Google Drive',
            'sharepoint' => 'SharePoint',
            'smb' => 'Carpeta de red',
            default => $type,
        };
    }

    /**
     * Enlace al original en Google Drive, o null si el documento no está allí
     * o ya no está disponible. El id se codifica: viene de la API remota.
     */
    public static function driveUrl(SourceView $source): ?string
    {
        if ('google_drive' !== $source->sourceType || null === $source->externalId || '' === $source->externalId) {
            return null;
        }

        return 'https://drive.google.com/file/d/'.rawurlencode($source->externalId).'/view';
    }
}
