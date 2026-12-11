<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\DocumentIngestion\Application\Event\DocumentReprocessRequested;
use App\DocumentIngestion\Application\Processing\DocumentProcessingQueue;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Document\Exception\InvalidStatusTransition;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ReprocessDocumentHandler
{
    public function __construct(
        private DocumentAccess $access,
        private DocumentRepository $documents,
        private DocumentProcessingQueue $queue,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws InvalidStatusTransition si el documento está en curso: solo se
     *                                 reprocesan documentos indexed o failed
     */
    public function __invoke(ReprocessDocument $command): void
    {
        $document = $this->access->manageableDocument($command->actor, $command->documentId);
        $previousStatus = $document->status();

        $now = $this->clock->now();
        $document->requestReprocess($now);
        $this->documents->save($document);

        $this->events->publish(new DocumentReprocessRequested(
            $command->actor,
            $document->id()->value,
            $document->departmentId()->value,
            $document->fileName()->value,
            $previousStatus->value,
            $document->generation(),
            $now,
        ));
        $this->queue->enqueue(new ProcessDocument($document->id()->value, $command->actor->userId, $document->generation()));
    }
}
