<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

use App\Shared\Domain\ValueObject\Uuid;

/**
 * Departamento propietario de un fragmento, o departamento autorizado de
 * quien pregunta. Es el id de un departamento de IdentityAccess, que Domain
 * no puede importar.
 */
final readonly class SourceDepartmentId extends Uuid
{
}
