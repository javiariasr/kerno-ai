<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Registra el documento como pending y pone en cola su procesamiento. Corre
 * dentro de la transacción de command.bus: el documento, el evento (y su
 * auditoría) y el mensaje en cola se confirman juntos.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class UploadDocumentHandler
{
    public function __construct(
        private DocumentRegistrar $registrar,
    ) {
    }

    public function __invoke(UploadDocument $command): void
    {
        $this->registrar->register(new NewDocumentFile(
            $command->actor,
            $command->documentId,
            $command->departmentId,
            $command->filePath,
            $command->originalFileName,
            $command->detectedMimeType,
        ));
    }
}
