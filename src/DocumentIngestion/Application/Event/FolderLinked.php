<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

final readonly class FolderLinked implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $mappingId,
        public string $connectionId,
        public string $departmentId,
        public string $remoteFolderId,
        public string $remoteFolderName,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
