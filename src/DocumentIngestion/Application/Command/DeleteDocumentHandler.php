<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\DocumentIngestion\Application\Event\DocumentDeleted;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Document\DocumentSource;
use App\DocumentIngestion\Domain\Document\Exception\DocumentManagedAtSource;
use App\DocumentIngestion\Domain\Index\ChunkIndex;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Borrado lógico del registro (queda para la auditoría) y borrado físico de
 * los fragmentos y los archivos: su contenido deja de poder recuperarse.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeleteDocumentHandler
{
    public function __construct(
        private DocumentAccess $access,
        private DocumentRepository $documents,
        private ChunkIndex $chunks,
        private DocumentStorage $storage,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(DeleteDocument $command): void
    {
        $document = $this->access->manageableDocument($command->actor, $command->documentId);
        if ($document->isDeleted()) {
            return;
        }
        if (DocumentSource::Upload !== $document->source()) {
            throw DocumentManagedAtSource::cannotDelete($document->id(), $document->source());
        }

        $previousStatus = $document->status();
        $chunkCount = $document->chunkCount();
        $now = $this->clock->now();

        $this->chunks->deleteForDocument($document->id());
        $document->delete($now);
        $this->documents->save($document);

        $this->events->publish(new DocumentDeleted(
            $command->actor,
            $document->id()->value,
            $document->departmentId()->value,
            $document->fileName()->value,
            $previousStatus->value,
            $chunkCount,
            $now,
        ));

        // Lo último: si algo anterior falla, la transacción se deshace y los
        // archivos siguen ahí.
        $this->storage->deleteDocument($document->departmentId(), $document->id());
    }
}
