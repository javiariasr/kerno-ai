<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\DocumentId;

/**
 * El departamento ya tiene un documento no borrado con el mismo contenido.
 * Lleva el id del existente para que la interfaz pueda enlazarlo.
 */
final class DuplicateDocument extends \DomainException
{
    private function __construct(
        string $message,
        public readonly DocumentId $existingId,
    ) {
        parent::__construct($message);
    }

    public static function of(DocumentId $existingId, ContentHash $hash): self
    {
        return new self(
            \sprintf('El departamento ya tiene el documento %s con el mismo contenido (SHA-256 %s).', $existingId, $hash),
            $existingId,
        );
    }
}
