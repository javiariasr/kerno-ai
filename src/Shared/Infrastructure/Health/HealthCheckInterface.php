<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Comprobación de una dependencia externa para el endpoint /health.
 * Toda implementación se registra sola con la etiqueta `kerno.health_check`.
 */
#[AutoconfigureTag(self::TAG)]
interface HealthCheckInterface
{
    public const string TAG = 'kerno.health_check';

    public function name(): string;

    public function check(): HealthCheckResult;
}
