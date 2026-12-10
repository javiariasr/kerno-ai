<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\Department;

interface DepartmentRepository
{
    public function save(Department $department): void;

    public function ofId(DepartmentId $id): ?Department;

    public function ofCode(DepartmentCode $code): ?Department;

    /**
     * Devuelve solo los que existen; quien llama compara con lo pedido para
     * detectar ids desconocidos.
     *
     * @param list<DepartmentId> $ids
     *
     * @return list<Department>
     */
    public function ofIds(array $ids): array;
}
