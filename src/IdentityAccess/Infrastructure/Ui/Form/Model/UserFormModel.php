<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Form\Model;

use App\IdentityAccess\Application\User\View\UserView;
use App\IdentityAccess\Domain\User\PlainPassword;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Datos mutables del alta y la edición de usuarios. El grupo "create" agrupa
 * lo que solo se pide al dar de alta.
 */
final class UserFormModel
{
    #[Assert\NotBlank(message: 'Indica un email.', groups: ['create'])]
    #[Assert\Email(groups: ['create'])]
    #[Assert\Length(max: 180, groups: ['create'])]
    public ?string $email = null;

    #[Assert\NotBlank(message: 'Indica el nombre completo.')]
    #[Assert\Length(max: 150)]
    public ?string $fullName = null;

    #[Assert\NotBlank(message: 'Elige un rol.')]
    public ?string $role = null;

    #[Assert\NotBlank(message: 'Indica una contraseña.', groups: ['create'])]
    #[Assert\Length(min: PlainPassword::MIN_LENGTH, groups: ['create'])]
    public ?string $plainPassword = null;

    /** @var list<string> */
    public array $departmentIds = [];

    public static function fromView(UserView $view): self
    {
        $model = new self();
        $model->email = $view->email;
        $model->fullName = $view->fullName;
        $model->role = $view->role;
        $model->departmentIds = array_map(static fn ($department): string => $department->id, $view->departments);

        return $model;
    }
}
