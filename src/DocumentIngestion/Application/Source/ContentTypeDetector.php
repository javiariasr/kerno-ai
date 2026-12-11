<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

/**
 * Tipo MIME real de un archivo local, detectado sobre su contenido. El tipo
 * que declara el proveedor solo sirve para descartar sin descargar.
 */
interface ContentTypeDetector
{
    public function detect(string $filePath): string;
}
