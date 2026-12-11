<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Subida manual de un archivo. documentId lo genera quien despacha el
 * comando (IdGenerator) para poder redirigir después a la ficha.
 */
final readonly class UploadDocument implements Command
{
    /**
     * @param string $filePath         archivo temporal de la subida, legible por el proceso
     * @param string $originalFileName nombre que envió el navegador
     * @param string $detectedMimeType tipo detectado por el servidor sobre el contenido, nunca el que declara el cliente
     */
    public function __construct(
        public SecurityContext $actor,
        public string $documentId,
        public string $departmentId,
        public string $filePath,
        public string $originalFileName,
        public string $detectedMimeType,
    ) {
    }
}
