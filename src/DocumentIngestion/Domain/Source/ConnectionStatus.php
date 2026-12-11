<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

/**
 * Resultado de la última comprobación de las credenciales.
 */
enum ConnectionStatus: string
{
    case Active = 'active';
    case Invalid = 'invalid';
}
