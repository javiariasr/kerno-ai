<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<FolderMappingId>
 */
final class FolderMappingIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return FolderMappingId::class;
    }
}
