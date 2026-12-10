<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\Shared\Application\Bus\Command;

/**
 * Alta de un administrador sin actor autenticado, para el primer arranque.
 * No lleva SecurityContext: solo debe despacharse desde la consola, donde
 * el acceso al servidor ya es la autorización. Ningún controlador HTTP lo
 * usa.
 */
final readonly class CreateInitialAdmin implements Command
{
    public function __construct(
        public string $userId,
        public string $email,
        public string $fullName,
        #[\SensitiveParameter]
        public string $plainPassword,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['plainPassword' => '***'] + get_object_vars($this);
    }
}
