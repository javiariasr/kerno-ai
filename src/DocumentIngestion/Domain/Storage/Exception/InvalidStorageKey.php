<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Storage\Exception;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Storage\StorageKey;

final class InvalidStorageKey extends \InvalidArgumentException
{
    public static function fromValue(string $value): self
    {
        return new self(\sprintf('"%s" no es una clave de almacenamiento válida ({departamento}/{documento}/{archivo}).', $value));
    }

    public static function invalidArtifactName(string $name): self
    {
        return new self(\sprintf('"%s" no es un nombre de archivo derivado válido.', $name));
    }

    public static function notOwnedBy(StorageKey $key, OwningDepartmentId $departmentId, DocumentId $documentId): self
    {
        return new self(\sprintf('La clave %s no pertenece al documento %s del departamento %s.', $key, $documentId, $departmentId));
    }

    public static function notAnArtifact(StorageKey $key): self
    {
        return new self(\sprintf('%s es el archivo original, no un archivo derivado.', $key));
    }
}
