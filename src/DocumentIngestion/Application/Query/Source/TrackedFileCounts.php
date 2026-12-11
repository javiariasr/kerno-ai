<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query\Source;

/**
 * Archivos rastreados de una vinculación por estado; skipped agrupa los
 * tres motivos de omisión.
 */
final readonly class TrackedFileCounts
{
    public function __construct(
        public int $pending = 0,
        public int $tracked = 0,
        public int $duplicate = 0,
        public int $skipped = 0,
        public int $failed = 0,
    ) {
    }

    public function total(): int
    {
        return $this->pending + $this->tracked + $this->duplicate + $this->skipped + $this->failed;
    }
}
