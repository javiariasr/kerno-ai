<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * La vinculación y sus archivos seguidos se borraron, con los documentos
 * importados (D26); cada documento publica además RemoteDocumentRemoved.
 */
final readonly class FolderUnlinked implements Event
{
    public function __construct(
        public SecurityContext $actor,
        public string $mappingId,
        public string $departmentId,
        public string $remoteFolderId,
        public string $remoteFolderName,
        public int $removedDocumentCount,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
