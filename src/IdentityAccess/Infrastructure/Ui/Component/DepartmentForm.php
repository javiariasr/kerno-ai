<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Component;

use App\IdentityAccess\Application\Department\Query\GetDepartment;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Infrastructure\Ui\Form\DepartmentType;
use App\IdentityAccess\Infrastructure\Ui\Form\Model\DepartmentFormModel;
use App\Shared\Application\Bus\QueryBus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Campos del formulario de departamento con validación en vivo. El envío lo
 * recibe DepartmentController, que es quien despacha el comando.
 */
#[AsLiveComponent]
#[IsGranted('ROLE_ADMIN')]
final class DepartmentForm extends AbstractController
{
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    #[LiveProp]
    public ?string $departmentId = null;

    public function __construct(
        private readonly QueryBus $queries,
        private readonly SecurityContextProvider $security,
    ) {
    }

    protected function instantiateForm(): FormInterface
    {
        if (null === $this->departmentId) {
            return $this->createForm(DepartmentType::class, new DepartmentFormModel());
        }

        $department = $this->queries->ask(new GetDepartment($this->security->current(), $this->departmentId));

        return $this->createForm(DepartmentType::class, DepartmentFormModel::fromView($department), ['is_edit' => true]);
    }
}
