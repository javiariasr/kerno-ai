<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

use App\DocumentIngestion\Domain\Document\Exception\DuplicateDocument;

interface DocumentRepository
{
    /**
     * @throws DuplicateDocument si otro documento no borrado del mismo
     *                           departamento tiene el mismo contenido (lo
     *                           garantiza la base de datos aunque dos subidas
     *                           lleguen a la vez)
     */
    public function save(Document $document): void;

    public function ofId(DocumentId $id): ?Document;

    /**
     * Documento no borrado del departamento con ese contenido, si existe.
     */
    public function activeIdWithHash(OwningDepartmentId $departmentId, ContentHash $hash): ?DocumentId;
}
