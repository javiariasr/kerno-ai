<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

/**
 * Cierra como failed un documento cuyo ProcessDocument agotó los reintentos
 * por fallos transitorios. Lo envía la infraestructura de Messenger con el
 * motivo del último error (timeout o service_unavailable).
 */
final readonly class MarkDocumentFailed
{
    /**
     * @param string $reason valor de FailureReason
     */
    public function __construct(
        public string $documentId,
        public string $requestedBy,
        public int $generation,
        public string $reason,
        public string $detail,
    ) {
    }
}
