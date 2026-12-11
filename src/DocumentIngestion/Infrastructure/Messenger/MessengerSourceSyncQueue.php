<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Messenger;

use App\DocumentIngestion\Application\Source\ImportRemoteFile;
use App\DocumentIngestion\Application\Source\SourceSyncQueue;
use App\DocumentIngestion\Application\Source\SyncFolderBinding;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * SyncFolderBinding va a async_source_sync e ImportRemoteFile a
 * async_source_import (messenger.yaml).
 */
final readonly class MessengerSourceSyncQueue implements SourceSyncQueue
{
    public function __construct(
        #[Autowire(service: 'ingestion.bus')]
        private MessageBusInterface $bus,
    ) {
    }

    public function enqueueSync(SyncFolderBinding $message): void
    {
        $this->bus->dispatch($message);
    }

    public function enqueueImport(ImportRemoteFile $message): void
    {
        $this->bus->dispatch($message);
    }
}
