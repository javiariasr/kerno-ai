<?php

declare(strict_types=1);

namespace App\Shared\Application\Bus;

interface CommandBus
{
    /**
     * Ejecuta el comando dentro de una transacción de base de datos. Si el
     * handler falla, se relanza su excepción original.
     */
    public function dispatch(Command $command): void;
}
