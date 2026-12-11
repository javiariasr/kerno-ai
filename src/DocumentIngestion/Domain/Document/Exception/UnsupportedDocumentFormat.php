<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

final class UnsupportedDocumentFormat extends \DomainException
{
    public static function fromMimeType(string $mimeType): self
    {
        return new self(\sprintf('El tipo de archivo "%s" no está admitido: solo PDF, DOCX, XLSX y PPTX.', $mimeType));
    }
}
