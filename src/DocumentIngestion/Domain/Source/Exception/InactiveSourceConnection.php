<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\SourceConnectionId;

/**
 * La conexión tiene credenciales no válidas: no se vincula ni se sincroniza
 * nada con ella hasta que se verifique de nuevo o se sustituyan.
 */
final class InactiveSourceConnection extends \DomainException
{
    public static function withId(SourceConnectionId $id): self
    {
        return new self(\sprintf('La conexión %s no está activa: sus credenciales no son válidas.', $id));
    }
}
