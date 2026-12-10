<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * Sustituye el conjunto completo de departamentos del usuario. Tiene efecto
 * en su siguiente petición.
 */
final readonly class ReassignUserDepartments implements Command
{
    /**
     * @param list<string> $departmentIds
     */
    public function __construct(
        public SecurityContext $actor,
        public string $userId,
        public array $departmentIds,
    ) {
    }
}
