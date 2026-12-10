<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui;

use App\IdentityAccess\Domain\User\Role;

/**
 * Nombres de los roles en la interfaz. Se recorre el enum para que un rol
 * nuevo obligue a darle nombre aquí.
 */
final class RoleLabels
{
    public static function of(Role|string $role): string
    {
        $role = \is_string($role) ? Role::tryFrom($role) : $role;

        return match ($role) {
            Role::Admin => 'Administrador',
            Role::Manager => 'Responsable',
            Role::User => 'Empleado',
            null => 'Desconocido',
        };
    }

    /**
     * @return array<string, string> nombre => valor, como espera ChoiceType
     */
    public static function choices(): array
    {
        $choices = [];
        foreach (Role::cases() as $role) {
            $choices[self::of($role)] = $role->value;
        }

        return $choices;
    }
}
