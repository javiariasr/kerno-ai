<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<SourceConnectionId>
 */
final class SourceConnectionIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return SourceConnectionId::class;
    }
}
