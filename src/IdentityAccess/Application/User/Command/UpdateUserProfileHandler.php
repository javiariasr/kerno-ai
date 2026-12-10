<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Event\UserRoleChanged;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Domain\User\Exception\UserNotFound;
use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Domain\User\UserRepository;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class UpdateUserProfileHandler
{
    public function __construct(
        private UserRepository $users,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(UpdateUserProfile $command): void
    {
        $command->actor->isAdmin() || throw AccessDenied::adminRequired($command->actor);

        $role = Role::fromString($command->role);
        // Sin esta regla el último administrador podría dejar la aplicación
        // sin nadie capaz de gestionarla.
        if ($command->actor->isUser($command->userId) && Role::Admin !== $role) {
            throw AccessDenied::ownAccount('quitar el rol de administrador de');
        }

        $id = new UserId($command->userId);
        $user = $this->users->ofId($id) ?? throw UserNotFound::withId($id);

        $previousRole = $user->role();
        $now = $this->clock->now();
        $user->rename($command->fullName, $now);
        $user->changeRole($role, $now);
        $this->users->save($user);

        // El cambio de nombre no se publica: no afecta a permisos ni a la
        // trazabilidad que exige la auditoría.
        if ($previousRole !== $role) {
            $this->events->publish(new UserRoleChanged($command->actor, $id->value, $previousRole->value, $role->value, $now));
        }
    }
}
