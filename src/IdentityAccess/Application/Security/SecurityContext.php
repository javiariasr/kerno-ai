<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Security;

use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Domain\User\UserId;

/**
 * Identidad del usuario que ejecuta una operación y lista cerrada de
 * departamentos a los que tiene acceso. Contrato público de IdentityAccess:
 * todo caso de uso de lectura o búsqueda de otros módulos lo recibe como
 * parámetro obligatorio.
 *
 * departmentIds contiene solo departamentos activos, sin duplicados y
 * ordenados. ROLE_ADMIN no amplía esa lista.
 */
final readonly class SecurityContext
{
    /**
     * @param non-empty-list<string> $roles
     * @param list<string>           $departmentIds
     */
    private function __construct(
        public string $userId,
        public string $email,
        public string $role,
        public array $roles,
        public array $departmentIds,
    ) {
    }

    /**
     * @param list<string> $departmentIds
     */
    public static function create(string $userId, string $email, Role $role, array $departmentIds): self
    {
        $ids = array_values(array_unique(array_map(
            static fn (string $id): string => (new DepartmentId($id))->value,
            $departmentIds,
        )));
        sort($ids);

        return new self(
            (new UserId($userId))->value,
            (new Email($email))->value,
            $role->value,
            $role->grantedRoles(),
            $ids,
        );
    }

    public function hasRole(string $role): bool
    {
        return \in_array($role, $this->roles, true);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(Role::Admin->value);
    }

    public function hasDepartment(string $departmentId): bool
    {
        return \in_array(strtolower($departmentId), $this->departmentIds, true);
    }

    /**
     * Valores para el pre-filtrado SQL (department_id = ANY(:ids)).
     *
     * @return list<string>
     */
    public function authorizedDepartmentIds(): array
    {
        return $this->departmentIds;
    }

    /**
     * Sin departamentos autorizados no hay contexto que consultar: el RAG debe
     * negarse a responder.
     */
    public function hasAuthorizedDepartments(): bool
    {
        return [] !== $this->departmentIds;
    }

    public function isUser(string $userId): bool
    {
        return strtolower($userId) === $this->userId;
    }
}
