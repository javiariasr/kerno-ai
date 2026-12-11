<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<SyncRunId>
 */
final class SyncRunIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return SyncRunId::class;
    }
}
