<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

use App\DocumentIngestion\Domain\Document\Exception\UnsupportedDocumentFormat;

/**
 * Formatos admitidos (decisión D11). El tipo MIME debe venir de la detección
 * del servidor, nunca del que declara el cliente.
 */
enum DocumentFormat: string
{
    case Pdf = 'pdf';
    case Docx = 'docx';
    case Xlsx = 'xlsx';
    case Pptx = 'pptx';

    public static function fromMimeType(string $mimeType): self
    {
        return self::tryFromMimeType($mimeType) ?? throw UnsupportedDocumentFormat::fromMimeType($mimeType);
    }

    public static function tryFromMimeType(string $mimeType): ?self
    {
        // finfo puede añadir parámetros: "application/pdf; charset=binary".
        $normalized = strtolower(trim(explode(';', $mimeType, 2)[0]));

        foreach (self::cases() as $format) {
            if ($format->mimeType() === $normalized) {
                return $format;
            }
        }

        return null;
    }

    public function mimeType(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Docx => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            self::Pptx => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        };
    }

    public function extension(): string
    {
        return $this->value;
    }
}
