<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

use App\Shared\Domain\ValueObject\Uuid;

/**
 * Fragmento indexado. No es estable: al reprocesar un documento sus
 * fragmentos se sustituyen por otros con ids nuevos. Por eso las citas no lo
 * guardan.
 */
final readonly class ChunkId extends Uuid
{
}
