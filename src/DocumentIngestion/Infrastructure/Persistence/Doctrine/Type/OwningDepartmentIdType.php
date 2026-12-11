<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<OwningDepartmentId>
 */
final class OwningDepartmentIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return OwningDepartmentId::class;
    }
}
