<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

/**
 * El proveedor rechazó las credenciales o la cuenta no tiene acceso a la
 * carpeta o al archivo. Reintentar no lo arregla: hace falta que alguien
 * cambie las credenciales o vuelva a compartir la carpeta.
 */
final class RemoteAccessDenied extends \RuntimeException
{
    public static function because(string $detail, ?\Throwable $previous = null): self
    {
        return new self($detail, 0, $previous);
    }
}
