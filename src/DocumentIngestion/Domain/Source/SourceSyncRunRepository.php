<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\SyncAlreadyInProgress;

interface SourceSyncRunRepository
{
    /**
     * @throws SyncAlreadyInProgress si la vinculación ya tiene otra ejecución
     *                               en cola o en curso (lo garantiza la base
     *                               de datos)
     */
    public function save(SourceSyncRun $run): void;

    public function ofId(SyncRunId $id): ?SourceSyncRun;

    public function activeOf(FolderMappingId $mappingId): ?SourceSyncRun;
}
