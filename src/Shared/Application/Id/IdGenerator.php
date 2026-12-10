<?php

declare(strict_types=1);

namespace App\Shared\Application\Id;

/**
 * Genera ids para agregados nuevos. Quien despacha un comando de creación
 * genera el id antes, porque CommandBus no devuelve valor y lo necesita
 * después (por ejemplo, para redirigir a la ficha creada).
 */
interface IdGenerator
{
    public function next(): string;
}
