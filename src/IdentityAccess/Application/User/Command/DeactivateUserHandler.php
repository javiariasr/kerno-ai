<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Event\UserDeactivated;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Domain\User\Exception\UserNotFound;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Domain\User\UserRepository;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeactivateUserHandler
{
    public function __construct(
        private UserRepository $users,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(DeactivateUser $command): void
    {
        $command->actor->isAdmin() || throw AccessDenied::adminRequired($command->actor);
        if ($command->actor->isUser($command->userId)) {
            throw AccessDenied::ownAccount('desactivar');
        }

        $id = new UserId($command->userId);
        $user = $this->users->ofId($id) ?? throw UserNotFound::withId($id);
        if (!$user->isActive()) {
            return;
        }

        $now = $this->clock->now();
        $user->deactivate($now);
        $this->users->save($user);

        $this->events->publish(new UserDeactivated($command->actor, $id->value, $now));
    }
}
