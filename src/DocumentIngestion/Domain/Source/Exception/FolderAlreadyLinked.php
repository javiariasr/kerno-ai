<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Source\RemoteId;

/**
 * Una carpeta solo puede vincularse una vez a cada departamento (D20).
 */
final class FolderAlreadyLinked extends \DomainException
{
    public static function to(RemoteId $folderId, OwningDepartmentId $departmentId): self
    {
        return new self(\sprintf('La carpeta %s ya está vinculada al departamento %s.', $folderId, $departmentId));
    }
}
