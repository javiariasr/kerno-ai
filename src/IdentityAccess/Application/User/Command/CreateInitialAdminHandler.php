<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Domain\User\Role;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateInitialAdminHandler
{
    public function __construct(
        private UserRegistrar $registrar,
    ) {
    }

    /**
     * Sin departamentos: en el primer arranque aún no existen, y un
     * administrador no tiene acceso implícito a ninguno.
     */
    public function __invoke(CreateInitialAdmin $command): void
    {
        $this->registrar->register(
            null,
            $command->userId,
            $command->email,
            $command->fullName,
            Role::Admin->value,
            $command->plainPassword,
            [],
        );
    }
}
