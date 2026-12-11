<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Messenger;

use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Processing\DocumentProcessingQueue;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class MessengerDocumentProcessingQueue implements DocumentProcessingQueue
{
    public function __construct(
        #[Autowire(service: 'ingestion.bus')]
        private MessageBusInterface $bus,
    ) {
    }

    public function enqueue(ProcessDocument $message): void
    {
        $this->bus->dispatch($message);
    }
}
