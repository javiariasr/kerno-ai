<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

/**
 * Mensaje asíncrono del procesamiento de un documento (ingestion.bus). No
 * es un Command de command.bus: su handler gestiona sus propias
 * transacciones cortas, porque Docling y Ollama pueden tardar minutos.
 *
 * Lleva el id de usuario y no un SecurityContext: el worker reconstruye el
 * contexto al procesarlo, con los departamentos de ese momento (D8).
 * generation permite descartar el mensaje si el documento se reprocesó
 * después de enviarlo.
 */
final readonly class ProcessDocument
{
    public function __construct(
        public string $documentId,
        public string $requestedBy,
        public int $generation,
    ) {
    }
}
