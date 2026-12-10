<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Component;

use App\IdentityAccess\Application\Department\Query\ListDepartments;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Application\User\Query\GetUser;
use App\IdentityAccess\Infrastructure\Ui\Form\DepartmentChoices;
use App\IdentityAccess\Infrastructure\Ui\Form\Model\UserFormModel;
use App\IdentityAccess\Infrastructure\Ui\Form\UserCreateType;
use App\IdentityAccess\Infrastructure\Ui\Form\UserEditType;
use App\Shared\Application\Bus\QueryBus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Campos del alta y de la edición de usuarios con validación en vivo. Las
 * contraseñas quedan fuera del componente: las pinta la página, fuera de su
 * elemento raíz, para que nunca acaben en las props serializadas en el HTML.
 * El envío lo recibe UserController.
 */
#[AsLiveComponent]
#[IsGranted('ROLE_ADMIN')]
final class UserForm extends AbstractController
{
    use ComponentWithFormTrait;
    use DefaultActionTrait;

    #[LiveProp]
    public ?string $userId = null;

    public function __construct(
        private readonly QueryBus $queries,
        private readonly SecurityContextProvider $security,
    ) {
    }

    protected function instantiateForm(): FormInterface
    {
        $actor = $this->security->current();

        if (null === $this->userId) {
            $departments = $this->queries->ask(new ListDepartments($actor, includeInactive: false));

            return $this->createForm(UserCreateType::class, new UserFormModel(), [
                'department_choices' => DepartmentChoices::of($departments),
            ]);
        }

        $user = $this->queries->ask(new GetUser($actor, $this->userId));

        return $this->createForm(UserEditType::class, UserFormModel::fromView($user));
    }
}
