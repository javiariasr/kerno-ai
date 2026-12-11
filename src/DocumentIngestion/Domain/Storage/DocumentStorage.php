<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Storage;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Storage\Exception\StoredFileNotFound;

/**
 * Almacenamiento de los archivos de cada documento, separado por
 * departamento según StorageKey.
 */
interface DocumentStorage
{
    /**
     * Copia al almacenamiento el archivo local indicado (la subida temporal).
     */
    public function store(StorageKey $key, string $sourcePath): void;

    /**
     * Abre el archivo para leerlo en streaming, sin cargarlo en memoria.
     * PHP no tiene tipo nativo para un recurso: de ahí mixed.
     *
     * @return resource
     *
     * @throws StoredFileNotFound
     */
    public function open(StorageKey $key): mixed;

    public function put(StorageKey $key, string $contents): void;

    /**
     * Contenido de un archivo derivado, o null si no existe.
     */
    public function get(StorageKey $key): ?string;

    public function exists(StorageKey $key): bool;

    /**
     * Elimina el original y todos los archivos derivados del documento. No
     * falla si ya no existían.
     */
    public function deleteDocument(OwningDepartmentId $departmentId, DocumentId $documentId): void;
}
