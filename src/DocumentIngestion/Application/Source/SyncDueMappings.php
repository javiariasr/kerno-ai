<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

/**
 * Pone en cola un escaneo de cada vinculación activa sin uno en curso y cuya
 * última sincronización correcta tiene al menos minIntervalSeconds. trigger
 * es scheduled (el Scheduler) o cli.
 */
final readonly class SyncDueMappings
{
    public function __construct(
        public string $trigger = 'scheduled',
        public int $minIntervalSeconds = 0,
    ) {
    }
}
