<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\User\Exception\InvalidRole;

/**
 * Rol de sistema. Ningún rol concede por sí mismo acceso a los documentos de
 * un departamento: eso depende solo de la pertenencia.
 */
enum Role: string
{
    case Admin = 'ROLE_ADMIN';
    case Manager = 'ROLE_MANAGER';
    case User = 'ROLE_USER';

    public static function fromString(string $value): self
    {
        return self::tryFrom($value) ?? throw InvalidRole::fromValue($value);
    }

    /**
     * Roles efectivos con la jerarquía ya expandida. Es la única definición de
     * la jerarquía: la capa de seguridad la toma de aquí.
     *
     * @return non-empty-list<string>
     */
    public function grantedRoles(): array
    {
        return match ($this) {
            self::Admin => [self::Admin->value, self::Manager->value, self::User->value],
            self::Manager => [self::Manager->value, self::User->value],
            self::User => [self::User->value],
        };
    }
}
