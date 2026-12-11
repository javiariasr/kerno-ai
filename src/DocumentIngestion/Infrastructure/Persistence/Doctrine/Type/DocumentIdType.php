<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<DocumentId>
 */
final class DocumentIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return DocumentId::class;
    }
}
