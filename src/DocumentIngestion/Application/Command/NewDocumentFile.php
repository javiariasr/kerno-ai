<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\DocumentIngestion\Domain\Document\DocumentSource;
use App\IdentityAccess\Application\Security\SecurityContext;

/**
 * Archivo que se va a registrar como documento, venga de una subida manual
 * o de un origen remoto.
 */
final readonly class NewDocumentFile
{
    /**
     * @param SecurityContext $actor            quien sube el archivo o el propietario de la vinculación (D13)
     * @param string          $filePath         archivo local temporal, legible por el proceso
     * @param string          $originalFileName nombre para mostrar y citar
     * @param string          $detectedMimeType tipo detectado por el servidor sobre el contenido, nunca el declarado por el cliente o el proveedor
     * @param string|null     $externalId       id del archivo en el origen; null en las subidas manuales
     */
    public function __construct(
        public SecurityContext $actor,
        public string $documentId,
        public string $departmentId,
        public string $filePath,
        public string $originalFileName,
        public string $detectedMimeType,
        public DocumentSource $source = DocumentSource::Upload,
        public ?string $externalId = null,
    ) {
    }
}
