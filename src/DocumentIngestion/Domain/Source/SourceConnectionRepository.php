<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionAlreadyExists;

interface SourceConnectionRepository
{
    /**
     * @throws SourceConnectionAlreadyExists si otra conexión del mismo
     *                                       proveedor usa la misma cuenta
     *
     * Tras esa excepción la unidad de trabajo del ORM queda cerrada: el
     * caso de uso no puede seguir escribiendo en la misma transacción.
     */
    public function save(SourceConnection $connection): void;

    public function ofId(SourceConnectionId $id): ?SourceConnection;
}
