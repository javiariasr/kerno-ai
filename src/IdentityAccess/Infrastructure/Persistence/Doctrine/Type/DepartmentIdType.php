<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Persistence\Doctrine\Type;

use App\IdentityAccess\Domain\Department\DepartmentId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<DepartmentId>
 */
final class DepartmentIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return DepartmentId::class;
    }
}
