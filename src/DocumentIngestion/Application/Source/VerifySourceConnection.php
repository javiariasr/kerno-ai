<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

final readonly class VerifySourceConnection implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $connectionId,
    ) {
    }
}
