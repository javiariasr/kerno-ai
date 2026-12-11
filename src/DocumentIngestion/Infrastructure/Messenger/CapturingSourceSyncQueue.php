<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Messenger;

use App\DocumentIngestion\Application\Source\ImportRemoteFile;
use App\DocumentIngestion\Application\Source\SourceSyncQueue;
use App\DocumentIngestion\Application\Source\SyncFolderBinding;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Normalmente pasa los mensajes a la cola real. kerno:documents:sync --now
 * activa la captura para manejarlos en su propio proceso, uno tras otro y
 * fuera de las transacciones que los generan; lo que quede sin manejar se
 * envía a la cola real al terminar.
 */
#[AsDecorator(SourceSyncQueue::class)]
final class CapturingSourceSyncQueue implements SourceSyncQueue
{
    /** @var list<SyncFolderBinding|ImportRemoteFile>|null */
    private ?array $captured = null;

    public function __construct(
        #[AutowireDecorated]
        private readonly SourceSyncQueue $inner,
    ) {
    }

    public function enqueueSync(SyncFolderBinding $message): void
    {
        null === $this->captured ? $this->inner->enqueueSync($message) : $this->captured[] = $message;
    }

    public function enqueueImport(ImportRemoteFile $message): void
    {
        null === $this->captured ? $this->inner->enqueueImport($message) : $this->captured[] = $message;
    }

    public function startCapturing(): void
    {
        $this->captured ??= [];
    }

    public function next(): SyncFolderBinding|ImportRemoteFile|null
    {
        return null === $this->captured ? null : array_shift($this->captured);
    }

    public function stopCapturing(): void
    {
        $pending = $this->captured ?? [];
        $this->captured = null;
        foreach ($pending as $message) {
            $message instanceof SyncFolderBinding ? $this->inner->enqueueSync($message) : $this->inner->enqueueImport($message);
        }
    }
}
