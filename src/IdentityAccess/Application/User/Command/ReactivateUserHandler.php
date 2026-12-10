<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Event\UserReactivated;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Domain\User\Exception\UserNotFound;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Domain\User\UserRepository;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ReactivateUserHandler
{
    public function __construct(
        private UserRepository $users,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(ReactivateUser $command): void
    {
        $command->actor->isAdmin() || throw AccessDenied::adminRequired($command->actor);

        $id = new UserId($command->userId);
        $user = $this->users->ofId($id) ?? throw UserNotFound::withId($id);
        if ($user->isActive()) {
            return;
        }

        $now = $this->clock->now();
        $user->reactivate($now);
        $this->users->save($user);

        $this->events->publish(new UserReactivated($command->actor, $id->value, $now));
    }
}
