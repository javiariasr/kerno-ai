<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User;

/**
 * Rol de sistema. La jerarquía (ADMIN incluye MANAGER, que incluye USER) se
 * declara en la configuración de seguridad, no aquí. Ningún rol concede por sí
 * mismo acceso a los documentos de un departamento: eso depende solo de la
 * pertenencia.
 */
enum Role: string
{
    case Admin = 'ROLE_ADMIN';
    case Manager = 'ROLE_MANAGER';
    case User = 'ROLE_USER';
}
