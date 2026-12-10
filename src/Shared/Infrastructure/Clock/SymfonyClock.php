<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Clock;

use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;

/**
 * Adaptador sobre el servicio clock de Symfony, para que
 * ClockSensitiveTrait::mockTime() funcione también en Domain y Application.
 */
final readonly class SymfonyClock implements Clock
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
    }
}
