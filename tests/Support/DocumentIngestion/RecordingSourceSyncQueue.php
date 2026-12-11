<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

use App\DocumentIngestion\Application\Source\ImportRemoteFile;
use App\DocumentIngestion\Application\Source\SourceSyncQueue;
use App\DocumentIngestion\Application\Source\SyncFolderBinding;

/**
 * Guarda los mensajes en lugar de enviarlos: el test decide cuándo se
 * procesan.
 */
final class RecordingSourceSyncQueue implements SourceSyncQueue
{
    /** @var list<SyncFolderBinding> */
    public array $syncs = [];

    /** @var list<ImportRemoteFile> */
    public array $imports = [];

    public function enqueueSync(SyncFolderBinding $message): void
    {
        $this->syncs[] = $message;
    }

    public function enqueueImport(ImportRemoteFile $message): void
    {
        $this->imports[] = $message;
    }

    public function reset(): void
    {
        $this->syncs = $this->imports = [];
    }
}
