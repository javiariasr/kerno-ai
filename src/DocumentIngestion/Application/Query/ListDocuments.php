<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Query;

/**
 * @implements Query<DocumentPage>
 */
final readonly class ListDocuments implements Query
{
    public function __construct(
        public SecurityContext $actor,
        public DocumentListCriteria $criteria,
    ) {
    }
}
