<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;

/**
 * Motivo por el que un archivo remoto no se importa: uno de los estados
 * skipped_* y una explicación para la interfaz.
 */
final readonly class ImportSkip
{
    public function __construct(
        public TrackedFileStatus $status,
        public string $detail,
    ) {
        if (!$status->isSkipped()) {
            throw InvalidRemoteReference::notASkipStatus($status);
        }
    }
}
