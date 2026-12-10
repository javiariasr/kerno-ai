<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Persistence\Doctrine\Type;

use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<DepartmentCode>
 */
final class DepartmentCodeType extends AbstractStringValueType
{
    protected function valueClass(): string
    {
        return DepartmentCode::class;
    }

    protected function fromString(string $value): DepartmentCode
    {
        return new DepartmentCode($value);
    }

    protected function toString(object $value): string
    {
        return $value->value;
    }
}
