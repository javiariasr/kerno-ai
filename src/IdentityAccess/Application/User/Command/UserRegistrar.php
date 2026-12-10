<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Event\UserRegistered;
use App\IdentityAccess\Application\Security\SecurityContext;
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

/**
 * Alta de usuario compartida por RegisterUserHandler (desde la
 * administración) y CreateInitialAdminHandler (desde la consola). La
 * autorización la decide cada handler antes de llamar aquí.
 */
final readonly class UserRegistrar
{
    public function __construct(
        private UserRepository $users,
        private AssignableDepartments $assignableDepartments,
        private PasswordHasher $passwordHasher,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @param list<string> $departmentIds
     * @param ?SecurityContext $actor null cuando el alta la hace el sistema
     */
    public function register(
        ?SecurityContext $actor,
        string $userId,
        string $email,
        string $fullName,
        string $role,
        #[\SensitiveParameter]
        string $plainPassword,
        array $departmentIds,
    ): void {
        $validEmail = new Email($email);
        if (null !== $this->users->ofEmail($validEmail)) {
            throw EmailAlreadyInUse::withEmail($validEmail);
        }

        $validRole = Role::fromString($role);
        $password = new PlainPassword($plainPassword);
        $departments = $this->assignableDepartments->load($departmentIds);

        $now = $this->clock->now();
        $user = User::register(
            new UserId($userId),
            $validEmail,
            $fullName,
            $validRole,
            $this->passwordHasher->hash($password),
            $departments,
            $now,
        );
        $this->users->save($user);

        $this->events->publish(new UserRegistered(
            $actor,
            $user->id()->value,
            $user->email()->value,
            $user->fullName(),
            $validRole->value,
            UserDepartmentIds::of($user),
            $now,
        ));
    }
}
