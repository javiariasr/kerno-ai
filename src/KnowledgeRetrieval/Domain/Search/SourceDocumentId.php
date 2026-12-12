<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

use App\Shared\Domain\ValueObject\Uuid;

/**
 * Documento del que sale un fragmento. Es el id de un documento de
 * DocumentIngestion, pero Domain no puede importar sus clases: aquí solo se
 * valida como UUID.
 */
final readonly class SourceDocumentId extends Uuid
{
}
