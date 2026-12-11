<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Source\TrackedRemoteFileId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<TrackedRemoteFileId>
 */
final class TrackedRemoteFileIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return TrackedRemoteFileId::class;
    }
}
