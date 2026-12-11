<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

/**
 * Fallo transitorio del proveedor (red, 5xx, cuota agotada tras los
 * reintentos del adaptador). Un listado interrumpido por este error nunca
 * se usa para detectar borrados (D19).
 */
final class RemoteSourceUnavailable extends \RuntimeException
{
    public static function because(string $detail, ?\Throwable $previous = null): self
    {
        return new self($detail, 0, $previous);
    }
}
