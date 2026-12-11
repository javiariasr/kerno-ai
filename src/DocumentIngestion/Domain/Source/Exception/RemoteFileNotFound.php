<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\RemoteId;

/**
 * El archivo desapareció entre el listado y la descarga.
 */
final class RemoteFileNotFound extends \RuntimeException
{
    public static function withId(RemoteId $id): self
    {
        return new self(\sprintf('El archivo remoto %s ya no existe o no es accesible.', $id));
    }
}
