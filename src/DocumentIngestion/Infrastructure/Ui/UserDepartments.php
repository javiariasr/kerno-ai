<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui;

use App\IdentityAccess\Application\Department\DepartmentReadModel;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\SecurityContext;

/**
 * Departamentos del usuario para los selectores de la interfaz: solo los de
 * su SecurityContext (activos), con su código y nombre.
 */
final readonly class UserDepartments
{
    public function __construct(
        private DepartmentReadModel $departments,
    ) {
    }

    /**
     * @return list<DepartmentView> ordenados por nombre
     */
    public function of(SecurityContext $context): array
    {
        $views = [];
        foreach ($context->authorizedDepartmentIds() as $id) {
            $view = $this->departments->byId($id);
            if (null !== $view && $view->active) {
                $views[] = $view;
            }
        }
        usort($views, static fn (DepartmentView $a, DepartmentView $b): int => strcoll($a->name, $b->name));

        return $views;
    }

    /**
     * @return array<string, string> "Nombre (CÓDIGO)" => id
     */
    public function choices(SecurityContext $context): array
    {
        $choices = [];
        foreach ($this->of($context) as $view) {
            $choices[\sprintf('%s (%s)', $view->name, $view->code)] = $view->id;
        }

        return $choices;
    }
}
