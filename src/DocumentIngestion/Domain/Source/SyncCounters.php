<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\InvalidSyncRun;

/**
 * Resultado del escaneo de una vinculación: cuántos archivos vio y qué se
 * decidió con cada uno. Las importaciones van después en mensajes propios
 * (D23); su resultado queda en cada archivo rastreado.
 */
final readonly class SyncCounters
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
        foreach (get_object_vars($this) as $name => $value) {
            if ($value < 0) {
                throw InvalidSyncRun::negativeCounter($name, $value);
            }
        }
    }

    public static function zero(): self
    {
        return new self();
    }
}
