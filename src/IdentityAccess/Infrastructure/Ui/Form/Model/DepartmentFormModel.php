<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Form\Model;

use App\IdentityAccess\Application\Department\View\DepartmentView;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Datos mutables del formulario. Las reglas repiten las del dominio para dar
 * respuesta inmediata; la validación definitiva sigue siendo la del dominio.
 */
final class DepartmentFormModel
{
    #[Assert\NotBlank(message: 'Indica un código.')]
    #[Assert\Regex(pattern: '/^[A-Z0-9_]{2,32}$/D', message: 'Entre 2 y 32 caracteres: letras sin tilde, números o guion bajo.')]
    public ?string $code = null;

    #[Assert\NotBlank(message: 'Indica un nombre.')]
    #[Assert\Length(max: 120)]
    public ?string $name = null;

    public static function fromView(DepartmentView $view): self
    {
        $model = new self();
        $model->code = $view->code;
        $model->name = $view->name;

        return $model;
    }
}
