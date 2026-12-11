<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Content;

use App\DocumentIngestion\Application\Source\ContentTypeDetector;

/**
 * libmagic (finfo), el mismo criterio que la subida manual.
 */
final readonly class FinfoContentTypeDetector implements ContentTypeDetector
{
    public function detect(string $filePath): string
    {
        $mimeType = new \finfo(\FILEINFO_MIME_TYPE)->file($filePath);

        return \is_string($mimeType) && '' !== $mimeType ? $mimeType : 'application/octet-stream';
    }
}
