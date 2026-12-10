<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\Command;

use App\IdentityAccess\Application\Event\DepartmentCreated;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\Department\DepartmentRepository;
use App\IdentityAccess\Domain\Department\Exception\DepartmentCodeAlreadyInUse;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateDepartmentHandler
{
    public function __construct(
        private DepartmentRepository $departments,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(CreateDepartment $command): void
    {
        $command->actor->isAdmin() || throw AccessDenied::adminRequired($command->actor);

        $code = new DepartmentCode($command->code);
        // La restricción UNIQUE de la base de datos cubre la carrera entre dos
        // altas simultáneas; esta comprobación da un error legible.
        if (null !== $this->departments->ofCode($code)) {
            throw DepartmentCodeAlreadyInUse::withCode($code);
        }

        $now = $this->clock->now();
        $department = Department::create(new DepartmentId($command->departmentId), $code, $command->name, $now);
        $this->departments->save($department);

        $this->events->publish(new DepartmentCreated(
            $command->actor,
            $department->id()->value,
            $department->code()->value,
            $department->name(),
            $now,
        ));
    }
}
