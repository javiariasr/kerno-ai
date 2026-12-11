<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

/**
 * Origen de una sincronización. Solo la manual lleva usuario solicitante:
 * la programada y la de consola actúan como el propietario (D13, D28).
 */
enum SyncTrigger: string
{
    case Scheduled = 'scheduled';
    case Manual = 'manual';
    case Cli = 'cli';

    public function requiresRequester(): bool
    {
        return self::Manual === $this;
    }
}
