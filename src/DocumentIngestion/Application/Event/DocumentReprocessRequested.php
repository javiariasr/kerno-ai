<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

final readonly class DocumentReprocessRequested implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $documentId,
        public string $departmentId,
        public string $fileName,
        public string $previousStatus,
        public int $generation,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
