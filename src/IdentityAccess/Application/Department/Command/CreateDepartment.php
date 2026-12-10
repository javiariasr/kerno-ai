<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * departmentId lo genera quien despacha (IdGenerator) para poder usarlo
 * después, ya que CommandBus no devuelve valor.
 */
final readonly class CreateDepartment implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $departmentId,
        public string $code,
        public string $name,
    ) {
    }
}
