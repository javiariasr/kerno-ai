<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

final readonly class DeleteDocument implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $documentId,
    ) {
    }
}
