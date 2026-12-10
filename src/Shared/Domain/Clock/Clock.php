<?php

declare(strict_types=1);

namespace App\Shared\Domain\Clock;

/**
 * Puerto de tiempo para Domain y Application. Permite fijar la hora en los
 * tests sin que estas capas dependan de symfony/clock.
 */
interface Clock
{
    /**
     * Instante actual, siempre en la zona horaria UTC.
     */
    public function now(): \DateTimeImmutable;
}
