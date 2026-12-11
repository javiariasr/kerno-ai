<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\DocumentId;

interface TrackedRemoteFileRepository
{
    public function save(TrackedRemoteFile $file): void;

    public function remove(TrackedRemoteFile $file): void;

    public function ofId(TrackedRemoteFileId $id): ?TrackedRemoteFile;

    public function ofMappingAndExternalId(FolderMappingId $mappingId, RemoteId $externalId): ?TrackedRemoteFile;

    /**
     * Todos los archivos rastreados de la vinculación, para compararlos con
     * el listado remoto.
     *
     * @return list<TrackedRemoteFile>
     */
    public function ofMapping(FolderMappingId $mappingId): array;

    public function ofDocument(DocumentId $documentId): ?TrackedRemoteFile;
}
