<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Doctrine\Type;

use App\KnowledgeRetrieval\Domain\Search\SourceDocumentId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<SourceDocumentId>
 */
final class SourceDocumentIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return SourceDocumentId::class;
    }
}
