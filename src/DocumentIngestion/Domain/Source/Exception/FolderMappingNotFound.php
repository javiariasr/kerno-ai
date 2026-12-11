<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\FolderMappingId;

/**
 * No existe o es de un departamento ajeno: quien llama no puede saber que
 * existe.
 */
final class FolderMappingNotFound extends \DomainException
{
    public static function withId(FolderMappingId $id): self
    {
        return new self(\sprintf('No existe la vinculación %s.', $id));
    }
}
