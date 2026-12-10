<?php

declare(strict_types=1);

namespace App\Shared\Application\Bus;

interface EventBus
{
    /**
     * Entrega los eventos de forma síncrona: si se publican desde un comando,
     * sus suscriptores corren dentro de la misma transacción. Un evento sin
     * suscriptores no es un error.
     */
    public function publish(Event ...$events): void;
}
