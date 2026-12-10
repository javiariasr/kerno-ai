<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\View;

/**
 * Lo mínimo para construir un SecurityContext. activeDepartmentIds ya viene
 * filtrado por departamentos activos desde la consulta SQL.
 */
final readonly class UserSecurityProfile
{
    /**
     * @param list<string> $activeDepartmentIds
     */
    public function __construct(
        public string $userId,
        public string $email,
        public string $role,
        public bool $active,
        public array $activeDepartmentIds,
    ) {
    }
}
