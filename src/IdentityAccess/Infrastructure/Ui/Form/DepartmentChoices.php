<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Ui\Form;

use App\IdentityAccess\Application\Department\View\DepartmentView;

final class DepartmentChoices
{
    /**
     * @param list<DepartmentView> $departments
     *
     * @return array<string, string> "Nombre (CÓDIGO)" => id, como espera ChoiceType
     */
    public static function of(array $departments): array
    {
        $choices = [];
        foreach ($departments as $department) {
            $choices[\sprintf('%s (%s)', $department->name, $department->code)] = $department->id;
        }

        return $choices;
    }
}
