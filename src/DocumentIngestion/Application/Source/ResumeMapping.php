<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

final readonly class ResumeMapping implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $mappingId,
    ) {
    }
}
