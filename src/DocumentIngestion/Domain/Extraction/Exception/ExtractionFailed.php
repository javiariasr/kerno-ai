<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Extraction\Exception;

use App\DocumentIngestion\Domain\Document\FailureReason;

/**
 * Fallo permanente: el mismo archivo volverá a fallar, así que no se
 * reintenta y el documento pasa a failed.
 */
final class ExtractionFailed extends \RuntimeException
{
    private function __construct(
        string $message,
        public readonly FailureReason $reason,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function rejected(string $detail, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('No se pudo extraer el contenido del documento: %s', $detail), FailureReason::ExtractionFailed, $previous);
    }

    public static function emptyContent(): self
    {
        return new self('La extracción no encontró texto ni tablas en el documento.', FailureReason::EmptyContent);
    }

    public static function unsupportedContent(string $detail): self
    {
        return new self(\sprintf('El contenido del archivo no es de un formato admitido: %s', $detail), FailureReason::UnsupportedFormat);
    }
}
