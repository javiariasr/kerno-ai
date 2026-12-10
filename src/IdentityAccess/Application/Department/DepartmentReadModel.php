<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department;

use App\IdentityAccess\Application\Department\View\DepartmentView;

/**
 * Lecturas para pantallas y listados, sin cargar agregados.
 */
interface DepartmentReadModel
{
    /**
     * Busca en código y nombre, sin distinguir mayúsculas. Ordenados por nombre.
     *
     * @return list<DepartmentView>
     */
    public function search(string $text, bool $includeInactive): array;

    public function byId(string $departmentId): ?DepartmentView;
}
