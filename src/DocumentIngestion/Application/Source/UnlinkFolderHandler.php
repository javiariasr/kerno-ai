<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Event\FolderUnlinked;
use App\DocumentIngestion\Application\Event\RemoteDocumentRemoved;
use App\DocumentIngestion\Domain\Source\Exception\FolderMappingNotFound;
use App\DocumentIngestion\Domain\Source\Exception\SyncAlreadyInProgress;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMappingRepository;
use App\DocumentIngestion\Domain\Source\SourceSyncRunRepository;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileRepository;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Corre en la transacción de command.bus. Los archivos del almacenamiento
 * se borran al final: si algo anterior falla, la transacción se deshace y
 * siguen ahí (como en DeleteDocumentHandler).
 *
 * No se desvincula con una sincronización en curso: escribiría archivos
 * seguidos de una vinculación que ya no existe.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class UnlinkFolderHandler
{
    public function __construct(
        private SourceAccess $access,
        private FolderDepartmentMappingRepository $mappings,
        private TrackedRemoteFileRepository $trackedFiles,
        private SourceSyncRunRepository $runs,
        private RemoteDocumentRemover $remover,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws AccessDenied
     * @throws FolderMappingNotFound
     * @throws SyncAlreadyInProgress
     */
    public function __invoke(UnlinkFolder $command): void
    {
        $mapping = $this->access->manageableMapping($command->actor, $command->mappingId);
        $now = $this->clock->now();

        $active = $this->runs->activeOf($mapping->id());
        if (null !== $active && !$active->isStale($now, RequestSourceSyncHandler::STALE_RUN_SECONDS)) {
            throw SyncAlreadyInProgress::forMapping($mapping->id());
        }

        $removed = [];
        foreach ($this->trackedFiles->ofMapping($mapping->id()) as $tracked) {
            $documentId = $tracked->documentId();
            if (null !== $documentId) {
                $document = $this->remover->remove($documentId, $mapping, $tracked->externalId(), RemoteDocumentRemoved::UNLINKED, $command->actor, null, $now);
                if (null !== $document) {
                    $removed[] = $document;
                }
            }
        }

        // La base de datos borra en cascada los archivos seguidos y las
        // ejecuciones de la vinculación.
        $this->mappings->remove($mapping);

        $this->events->publish(new FolderUnlinked(
            $command->actor,
            $mapping->id()->value,
            $mapping->departmentId()->value,
            $mapping->remoteFolderId()->value,
            $mapping->remoteFolderName(),
            \count($removed),
            $now,
        ));

        $this->remover->deleteFiles(...$removed);
    }
}
