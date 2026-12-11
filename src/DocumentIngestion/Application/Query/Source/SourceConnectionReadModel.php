<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query\Source;

/**
 * Conexiones con proveedores. No dependen de un departamento: los casos de
 * uso que las leen exigen ROLE_ADMIN (D25).
 */
interface SourceConnectionReadModel
{
    /**
     * @return list<SourceConnectionView>
     */
    public function list(): array;

    public function byId(string $connectionId): ?SourceConnectionView;
}
