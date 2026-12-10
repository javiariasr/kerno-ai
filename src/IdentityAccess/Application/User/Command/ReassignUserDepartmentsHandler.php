<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Event\UserDepartmentsReassigned;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Domain\User\Exception\UserNotFound;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Domain\User\UserRepository;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ReassignUserDepartmentsHandler
{
    public function __construct(
        private UserRepository $users,
        private AssignableDepartments $assignableDepartments,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(ReassignUserDepartments $command): void
    {
        $command->actor->isAdmin() || throw AccessDenied::adminRequired($command->actor);

        $id = new UserId($command->userId);
        $user = $this->users->ofId($id) ?? throw UserNotFound::withId($id);
        $departments = $this->assignableDepartments->load($command->departmentIds);

        $previous = UserDepartmentIds::of($user);
        $now = $this->clock->now();
        $user->reassignDepartments($departments, $now);
        $current = UserDepartmentIds::of($user);
        if ($previous === $current) {
            return;
        }

        $this->users->save($user);
        $this->events->publish(new UserDepartmentsReassigned($command->actor, $id->value, $previous, $current, $now));
    }
}
