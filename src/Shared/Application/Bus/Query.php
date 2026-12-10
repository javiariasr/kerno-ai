<?php

declare(strict_types=1);

namespace App\Shared\Application\Bus;

/**
 * Marca los mensajes de lectura. TResult documenta lo que devuelve su handler
 * para que QueryBus::ask() quede tipado en PHPStan.
 *
 * @template-covariant TResult
 */
interface Query
{
}
