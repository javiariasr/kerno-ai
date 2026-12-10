<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RegisterUserHandler
{
    public function __construct(
        private UserRegistrar $registrar,
    ) {
    }

    public function __invoke(RegisterUser $command): void
    {
        $command->actor->isAdmin() || throw AccessDenied::adminRequired($command->actor);

        $this->registrar->register(
            $command->actor,
            $command->userId,
            $command->email,
            $command->fullName,
            $command->role,
            $command->plainPassword,
            $command->departmentIds,
        );
    }
}
