<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Domain\Source\SyncCounters;

/**
 * Contadores mutables de un escaneo en curso; SyncCounters es el resultado.
 *
 * @internal
 */
final class SyncTally
{
    public function __construct(
        public int $seen = 0,
        public int $new = 0,
        public int $changed = 0,
        public int $unchanged = 0,
        public int $removed = 0,
        public int $skipped = 0,
        public int $duplicates = 0,
    ) {
    }

    public function counters(): SyncCounters
    {
        return new SyncCounters($this->seen, $this->new, $this->changed, $this->unchanged, $this->removed, $this->skipped, $this->duplicates);
    }
}
