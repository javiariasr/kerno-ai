<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Component;

use App\IdentityAccess\Application\Department\Query\ListDepartments;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\IdentityAccess\Application\User\Command\ReactivateUser;
use App\IdentityAccess\Application\User\Query\GetUser;
use App\IdentityAccess\Application\User\Query\ListUsers;
use App\IdentityAccess\Application\User\View\UserPage;
use App\IdentityAccess\Domain\User\Exception\UserNotFound;
use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Infrastructure\Ui\RoleLabels;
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
final class UserTable extends AbstractController
{
    use DefaultActionTrait;

    public const int PER_PAGE = 25;

    #[LiveProp(writable: true, onUpdated: 'resetPage')]
    public string $query = '';

    /** Id del departamento o cadena vacía para no filtrar. */
    #[LiveProp(writable: true, onUpdated: 'resetPage')]
    public string $departmentId = '';

    /** Valor de Role o cadena vacía para no filtrar. */
    #[LiveProp(writable: true, onUpdated: 'resetPage')]
    public string $role = '';

    /** "active", "inactive" o cadena vacía para no filtrar. */
    #[LiveProp(writable: true, onUpdated: 'resetPage')]
    public string $status = '';

    #[LiveProp(writable: true)]
    public int $page = 1;

    public ?string $error = null;

    public function __construct(
        private readonly QueryBus $queries,
        private readonly CommandBus $commands,
        private readonly SecurityContextProvider $security,
    ) {
    }

    public function resetPage(): void
    {
        $this->page = 1;
    }

    public function getUsers(): UserPage
    {
        // Las props llegan del navegador: un filtro que no sea un valor
        // conocido se ignora en lugar de acabar en una excepción.
        $departmentIds = array_map(static fn (DepartmentView $d): string => $d->id, $this->getDepartments());

        return $this->queries->ask(new ListUsers(
            $this->security->current(),
            $this->query,
            \in_array($this->departmentId, $departmentIds, true) ? $this->departmentId : null,
            null !== Role::tryFrom($this->role) ? $this->role : null,
            match ($this->status) {
                'active' => true,
                'inactive' => false,
                default => null,
            },
            max(1, $this->page),
            self::PER_PAGE,
        ));
    }

    /**
     * @return list<DepartmentView>
     */
    public function getDepartments(): array
    {
        return $this->queries->ask(new ListDepartments($this->security->current()));
    }

    /**
     * @return array<string, string> valor => nombre
     */
    public function getRoleOptions(): array
    {
        return array_flip(RoleLabels::choices());
    }

    public function roleLabel(string $role): string
    {
        return RoleLabels::of($role);
    }

    #[LiveAction]
    public function goToPage(#[LiveArg] int $page): void
    {
        $this->page = max(1, $page);
    }

    #[LiveAction]
    public function toggleActive(#[LiveArg] string $id): void
    {
        $actor = $this->security->current();

        try {
            $user = $this->queries->ask(new GetUser($actor, $id));
        } catch (UserNotFound|InvalidUuid $e) {
            throw $this->createNotFoundException('Usuario no encontrado.', $e);
        }

        try {
            $this->commands->dispatch($user->active
                ? new DeactivateUser($actor, $user->id)
                : new ReactivateUser($actor, $user->id));
        } catch (AccessDenied $e) {
            // El componente ya exige ROLE_ADMIN: aquí solo llega el intento
            // de desactivar la propia cuenta.
            $this->error = $e->getMessage();
        }
    }
}
