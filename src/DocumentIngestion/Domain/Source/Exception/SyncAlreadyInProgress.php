<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\FolderMappingId;

/**
 * Ya hay una sincronización en cola o en curso para la vinculación (D24).
 */
final class SyncAlreadyInProgress extends \DomainException
{
    public static function forMapping(FolderMappingId $mappingId): self
    {
        return new self(\sprintf('La vinculación %s ya tiene una sincronización en cola o en curso.', $mappingId));
    }
}
