<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Event\UserPasswordReset;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Domain\Security\PasswordHasher;
use App\IdentityAccess\Domain\User\Exception\UserNotFound;
use App\IdentityAccess\Domain\User\PlainPassword;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Domain\User\UserRepository;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ResetUserPasswordHandler
{
    public function __construct(
        private UserRepository $users,
        private PasswordHasher $passwordHasher,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(ResetUserPassword $command): void
    {
        $command->actor->isAdmin() || throw AccessDenied::adminRequired($command->actor);

        $id = new UserId($command->userId);
        $user = $this->users->ofId($id) ?? throw UserNotFound::withId($id);
        $hash = $this->passwordHasher->hash(new PlainPassword($command->plainPassword));

        $now = $this->clock->now();
        $user->changePassword($hash, $now);
        $this->users->save($user);

        $this->events->publish(new UserPasswordReset($command->actor, $id->value, $now));
    }
}
