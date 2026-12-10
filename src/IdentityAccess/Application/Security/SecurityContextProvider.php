<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Security;

use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;

interface SecurityContextProvider
{
    /**
     * Contexto del usuario de la petición en curso.
     *
     * @throws NotAuthenticated si no hay sesión o el usuario ya no está activo
     */
    public function current(): SecurityContext;

    /**
     * Contexto de un usuario concreto, leído en este momento de la base de
     * datos (consola, mensajes asíncronos).
     *
     * @throws NotAuthenticated si el usuario no existe o no está activo
     */
    public function forUser(string $userId): SecurityContext;
}
