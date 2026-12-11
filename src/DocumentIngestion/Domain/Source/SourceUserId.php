<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\Shared\Domain\ValueObject\Uuid;

/**
 * Usuario de IdentityAccess que registra una conexión, vincula una carpeta,
 * es propietario de una vinculación (D13) o pide una sincronización. Domain
 * no puede importar las clases de IdentityAccess: aquí solo es un UUID.
 */
final readonly class SourceUserId extends Uuid
{
}
