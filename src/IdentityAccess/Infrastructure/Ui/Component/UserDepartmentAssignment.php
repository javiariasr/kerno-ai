<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Component;

use App\IdentityAccess\Application\Department\Query\ListDepartments;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\IdentityAccess\Application\User\Query\GetUser;
use App\IdentityAccess\Application\User\View\UserDepartmentView;
use App\IdentityAccess\Application\User\View\UserView;
use App\IdentityAccess\Domain\Department\Exception\DepartmentInactive;
use App\IdentityAccess\Domain\Department\Exception\DepartmentNotFound;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Domain\Exception\InvalidUuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Reasignación de departamentos de un usuario con vista previa de los
 * cambios (+Taller −Comercial) antes de guardar.
 */
#[AsLiveComponent]
#[IsGranted('ROLE_ADMIN')]
final class UserDepartmentAssignment extends AbstractController
{
    use DefaultActionTrait;

    #[LiveProp]
    public string $userId = '';

    /** @var array<mixed> ids marcados; llegan del navegador sin validar */
    #[LiveProp(writable: true)]
    public array $selected = [];

    public ?string $message = null;

    public ?string $error = null;

    private ?UserView $user = null;

    public function __construct(
        private readonly QueryBus $queries,
        private readonly CommandBus $commands,
        private readonly SecurityContextProvider $security,
    ) {
    }

    /**
     * Recibe la vista ya cargada por el controlador para no consultar de
     * nuevo al montar.
     */
    public function mount(UserView $user): void
    {
        $this->userId = $user->id;
        $this->selected = $this->idsOf($user->departments);
        $this->user = $user;
    }

    /**
     * Departamentos activos más los asignados aunque estén inactivos, para
     * que se puedan quitar.
     *
     * @return list<DepartmentView>
     */
    public function getOptions(): array
    {
        $current = $this->idsOf($this->user()->departments);
        $all = $this->queries->ask(new ListDepartments($this->security->current()));

        return array_values(array_filter(
            $all,
            static fn (DepartmentView $d): bool => $d->active || \in_array($d->id, $current, true),
        ));
    }

    /**
     * @return array{added: list<string>, removed: list<string>} nombres de departamento
     */
    public function getChanges(): array
    {
        $current = $this->idsOf($this->user()->departments);
        $selected = $this->selectedIds();
        $changes = ['added' => [], 'removed' => []];

        foreach ($this->getOptions() as $department) {
            $isSelected = \in_array($department->id, $selected, true);
            $isCurrent = \in_array($department->id, $current, true);
            if ($isSelected && !$isCurrent) {
                $changes['added'][] = $department->name;
            } elseif (!$isSelected && $isCurrent) {
                $changes['removed'][] = $department->name;
            }
        }

        return $changes;
    }

    public function isSelected(string $departmentId): bool
    {
        return \in_array($departmentId, $this->selectedIds(), true);
    }

    #[LiveAction]
    public function save(): void
    {
        try {
            $this->commands->dispatch(new ReassignUserDepartments(
                $this->security->current(),
                $this->userId,
                $this->selectedIds(),
            ));
            $this->message = 'Departamentos actualizados.';
        } catch (DepartmentInactive) {
            $this->error = 'Hay departamentos inactivos marcados: desmárcalos o reactívalos antes de guardar.';
        } catch (DepartmentNotFound|InvalidUuid) {
            $this->error = 'Alguno de los departamentos marcados ya no existe.';
        }

        $this->user = null;
    }

    private function user(): UserView
    {
        return $this->user ??= $this->queries->ask(new GetUser($this->security->current(), $this->userId));
    }

    /**
     * @return list<string>
     */
    private function selectedIds(): array
    {
        return array_values(array_unique(array_filter($this->selected, \is_string(...))));
    }

    /**
     * @param list<UserDepartmentView> $departments
     *
     * @return list<string>
     */
    private function idsOf(array $departments): array
    {
        return array_map(static fn (UserDepartmentView $d): string => $d->id, $departments);
    }
}
