<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Storage\Exception;

use App\DocumentIngestion\Domain\Storage\StorageKey;

final class StoredFileNotFound extends \RuntimeException
{
    public static function forKey(StorageKey $key): self
    {
        return new self(\sprintf('No existe el archivo %s en el almacenamiento de documentos.', $key));
    }
}
