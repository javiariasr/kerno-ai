<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

/**
 * Cola de la sincronización de orígenes remotos (D23, D24): un mensaje por
 * escaneo de vinculación y otro por archivo que hay que importar. Si se
 * llama dentro de una transacción, el mensaje se confirma con ella.
 */
interface SourceSyncQueue
{
    public function enqueueSync(SyncFolderBinding $message): void;

    public function enqueueImport(ImportRemoteFile $message): void;
}
