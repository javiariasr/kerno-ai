<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentSource;

/**
 * Un documento importado de una carpeta vinculada no se borra a mano (D25):
 * se quita de la carpeta o se desvincula la carpeta.
 */
final class DocumentManagedAtSource extends \DomainException
{
    public static function cannotDelete(DocumentId $id, DocumentSource $source): self
    {
        return new self(\sprintf('El documento %s viene de %s y se gestiona desde su carpeta vinculada.', $id->value, $source->value));
    }
}
