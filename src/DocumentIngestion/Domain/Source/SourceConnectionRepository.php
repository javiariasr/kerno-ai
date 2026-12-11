<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionAlreadyExists;

interface SourceConnectionRepository
{
    /**
     * @throws SourceConnectionAlreadyExists si otra conexión del mismo
     *                                       proveedor usa la misma cuenta
     */
    public function save(SourceConnection $connection): void;

    public function ofId(SourceConnectionId $id): ?SourceConnection;
}
