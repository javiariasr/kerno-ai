<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<SourceUserId>
 */
final class SourceUserIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return SourceUserId::class;
    }
}
