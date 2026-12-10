<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

/**
 * userId lo genera quien despacha (IdGenerator) para poder usarlo después.
 */
final readonly class RegisterUser implements Command
{
    /**
     * @param list<string> $departmentIds
     */
    public function __construct(
        public SecurityContext $actor,
        public string $userId,
        public string $email,
        public string $fullName,
        public string $role,
        #[\SensitiveParameter]
        public string $plainPassword,
        public array $departmentIds,
    ) {
    }

    /**
     * Evita que la contraseña aparezca en volcados de Messenger o del profiler.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['plainPassword' => '***'] + get_object_vars($this);
    }
}
