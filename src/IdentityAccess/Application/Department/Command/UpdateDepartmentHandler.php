<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\Command;

use App\IdentityAccess\Application\Event\DepartmentUpdated;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\Department\DepartmentRepository;
use App\IdentityAccess\Domain\Department\Exception\DepartmentNotFound;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class UpdateDepartmentHandler
{
    public function __construct(
        private DepartmentRepository $departments,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(UpdateDepartment $command): void
    {
        $command->actor->isAdmin() || throw AccessDenied::adminRequired($command->actor);

        $id = new DepartmentId($command->departmentId);
        $department = $this->departments->ofId($id) ?? throw DepartmentNotFound::withId($id);

        $previousName = $department->name();
        $now = $this->clock->now();
        $department->rename($command->name, $now);
        if ($department->name() === $previousName) {
            return;
        }

        $this->departments->save($department);
        $this->events->publish(new DepartmentUpdated(
            $command->actor,
            $id->value,
            $department->code()->value,
            $previousName,
            $department->name(),
            $now,
        ));
    }
}
