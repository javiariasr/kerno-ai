<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Component;

use App\IdentityAccess\Application\Department\Command\DeactivateDepartment;
use App\IdentityAccess\Application\Department\Command\ReactivateDepartment;
use App\IdentityAccess\Application\Department\Query\GetDepartment;
use App\IdentityAccess\Application\Department\Query\ListDepartments;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Domain\Department\Exception\DepartmentNotFound;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Domain\Exception\InvalidUuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent]
#[IsGranted('ROLE_ADMIN')]
final class DepartmentTable extends AbstractController
{
    use DefaultActionTrait;

    #[LiveProp(writable: true)]
    public string $query = '';

    #[LiveProp(writable: true)]
    public bool $showInactive = false;

    public function __construct(
        private readonly QueryBus $queries,
        private readonly CommandBus $commands,
        private readonly SecurityContextProvider $security,
    ) {
    }

    /**
     * @return list<DepartmentView>
     */
    public function getDepartments(): array
    {
        return $this->queries->ask(new ListDepartments($this->security->current(), $this->query, $this->showInactive));
    }

    #[LiveAction]
    public function toggleActive(#[LiveArg] string $id): void
    {
        $actor = $this->security->current();

        try {
            $department = $this->queries->ask(new GetDepartment($actor, $id));
        } catch (DepartmentNotFound|InvalidUuid $e) {
            throw $this->createNotFoundException('Departamento no encontrado.', $e);
        }

        $this->commands->dispatch($department->active
            ? new DeactivateDepartment($actor, $department->id)
            : new ReactivateDepartment($actor, $department->id));
    }
}
