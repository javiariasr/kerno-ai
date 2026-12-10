<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\User\User;

/**
 * Ids de departamento de un usuario como lista ordenada de strings, el
 * formato de los eventos públicos.
 */
final class UserDepartmentIds
{
    /**
     * @return list<string>
     */
    public static function of(User $user): array
    {
        $ids = array_map(static fn (DepartmentId $id): string => $id->value, $user->departmentIds());
        sort($ids);

        return $ids;
    }
}
