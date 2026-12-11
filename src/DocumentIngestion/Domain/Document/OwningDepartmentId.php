<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

use App\Shared\Domain\ValueObject\Uuid;

/**
 * Departamento propietario del documento. Es el id de un departamento de
 * IdentityAccess, pero Domain no puede importar sus clases: aquí solo se
 * valida como UUID.
 */
final readonly class OwningDepartmentId extends Uuid
{
}
