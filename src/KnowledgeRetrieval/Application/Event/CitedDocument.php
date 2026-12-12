<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Event;

/**
 * Documento citado en una respuesta, en la versión que leyó el modelo.
 */
final readonly class CitedDocument
{
    public function __construct(
        public string $documentId,
        public string $departmentId,
        public int $generation,
    ) {
    }
}
