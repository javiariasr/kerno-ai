<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Event\UserRegistered;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Domain\Security\PasswordHasher;
use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\Exception\EmailAlreadyInUse;
use App\IdentityAccess\Domain\User\PlainPassword;
use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Domain\User\User;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Domain\User\UserRepository;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RegisterUserHandler
{
    public function __construct(
        private UserRepository $users,
        private AssignableDepartments $assignableDepartments,
        private PasswordHasher $passwordHasher,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(RegisterUser $command): void
    {
        $command->actor->isAdmin() || throw AccessDenied::adminRequired($command->actor);

        $email = new Email($command->email);
        if (null !== $this->users->ofEmail($email)) {
            throw EmailAlreadyInUse::withEmail($email);
        }

        $role = Role::fromString($command->role);
        $password = new PlainPassword($command->plainPassword);
        $departments = $this->assignableDepartments->load($command->departmentIds);

        $now = $this->clock->now();
        $user = User::register(
            new UserId($command->userId),
            $email,
            $command->fullName,
            $role,
            $this->passwordHasher->hash($password),
            $departments,
            $now,
        );
        $this->users->save($user);

        $this->events->publish(new UserRegistered(
            $command->actor,
            $user->id()->value,
            $user->email()->value,
            $user->fullName(),
            $role->value,
            UserDepartmentIds::of($user),
            $now,
        ));
    }
}
