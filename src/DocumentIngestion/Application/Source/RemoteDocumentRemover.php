<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Event\RemoteDocumentRemoved;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Index\ChunkIndex;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\EventBus;

/**
 * Borra un documento importado igual que DeleteDocumentHandler: borrado
 * lógico del registro (para la auditoría) y borrado físico de fragmentos y
 * archivos, de modo que su contenido deja de poder recuperarse.
 *
 * Se hace en dos pasos: remove() dentro de la transacción y deleteFiles()
 * después de confirmarla. Si la transacción se deshace, los archivos
 * siguen ahí.
 */
final readonly class RemoteDocumentRemover
{
    public function __construct(
        private DocumentRepository $documents,
        private ChunkIndex $chunks,
        private DocumentStorage $storage,
        private EventBus $events,
    ) {
    }

    /**
     * @return Document|null el documento borrado, para deleteFiles(); null si ya no existía
     */
    public function remove(
        DocumentId $documentId,
        FolderDepartmentMapping $mapping,
        RemoteId $externalId,
        string $reason,
        ?SecurityContext $actor,
        ?SyncTrigger $trigger,
        \DateTimeImmutable $now,
    ): ?Document {
        $document = $this->documents->ofId($documentId);
        // Un documento de otro departamento nunca se borra desde esta
        // vinculación, aunque un dato inconsistente lo apunte.
        if (null === $document || $document->isDeleted() || !$document->departmentId()->equals($mapping->departmentId())) {
            return null;
        }

        $previousStatus = $document->status();
        $chunkCount = $document->chunkCount();

        $this->chunks->deleteForDocument($document->id());
        $document->delete($now);
        $this->documents->save($document);

        $this->events->publish(new RemoteDocumentRemoved(
            $actor,
            $document->id()->value,
            $document->departmentId()->value,
            $mapping->id()->value,
            $externalId->value,
            $document->fileName()->value,
            $previousStatus->value,
            $chunkCount,
            $reason,
            $trigger?->value,
            $now,
        ));

        return $document;
    }

    public function deleteFiles(Document ...$documents): void
    {
        foreach ($documents as $document) {
            $this->storage->deleteDocument($document->departmentId(), $document->id());
        }
    }
}
