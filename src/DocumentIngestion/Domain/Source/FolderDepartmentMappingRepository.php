<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\FolderAlreadyLinked;

interface FolderDepartmentMappingRepository
{
    /**
     * @throws FolderAlreadyLinked si la carpeta ya está vinculada al mismo departamento
     *
     * Tras esa excepción la unidad de trabajo del ORM queda cerrada: el
     * caso de uso no puede seguir escribiendo en la misma transacción.
     */
    public function save(FolderDepartmentMapping $mapping): void;

    public function ofId(FolderMappingId $id): ?FolderDepartmentMapping;

    /**
     * Elimina la vinculación junto con sus archivos rastreados y su historial
     * de sincronizaciones. Los documentos importados los borra antes quien
     * llama (D26).
     */
    public function remove(FolderDepartmentMapping $mapping): void;

    /**
     * Vinculaciones activas, para el escaneo periódico.
     *
     * @return list<FolderMappingId>
     */
    public function activeIds(): array;

    /**
     * Vinculaciones (de cualquier estado salvo suspendida) cuyo propietario
     * es el usuario, para suspenderlas si pierde el acceso (D13).
     *
     * @return list<FolderDepartmentMapping>
     */
    public function notSuspendedOwnedBy(SourceUserId $ownerId): array;
}
