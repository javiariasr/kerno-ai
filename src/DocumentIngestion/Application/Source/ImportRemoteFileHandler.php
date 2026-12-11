<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Command\DocumentRegistrar;
use App\DocumentIngestion\Application\Command\NewDocumentFile;
use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Event\FolderMappingSuspended;
use App\DocumentIngestion\Application\Event\RemoteDocumentContentReplaced;
use App\DocumentIngestion\Application\Event\RemoteDocumentRemoved;
use App\DocumentIngestion\Application\Processing\DocumentProcessingQueue;
use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Document\DocumentSource;
use App\DocumentIngestion\Domain\Document\Exception\DuplicateDocument;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Source\Exception\InactiveSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileNotFound;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileTooLarge;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionNotFound;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMappingRepository;
use App\DocumentIngestion\Domain\Source\ImportSkip;
use App\DocumentIngestion\Domain\Source\RemoteDocumentSource;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SuspensionReason;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFile;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileId;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileRepository;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Application\Id\IdGenerator;
use App\Shared\Application\Transaction\TransactionRunner;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Descarga un archivo pendiente a un temporal e importa su contenido en
 * nombre del propietario de la vinculación (D13). La descarga queda fuera
 * de las transacciones.
 *
 * - El formato se detecta sobre los bytes descargados, nunca se toma el que
 *   declara el proveedor.
 * - El SHA-256 confirma el cambio (D16): si coincide con el del documento,
 *   solo se actualiza la huella (y el nombre, si cambió: D18).
 * - Archivo nuevo: DocumentRegistrar; si el contenido ya existe en el
 *   departamento, queda como duplicado (D9).
 * - Archivo modificado: el mismo documento con el contenido nuevo y una
 *   generación más (D17).
 * - Demasiado grande o formato no admitido: queda omitido. No encontrado o
 *   sin acceso: import_failed, y el siguiente escaneo decide. Un fallo
 *   transitorio se relanza para que Messenger reintente.
 */
#[AsMessageHandler(bus: 'ingestion.bus')]
final readonly class ImportRemoteFileHandler
{
    public function __construct(
        private TrackedRemoteFileRepository $trackedFiles,
        private FolderDepartmentMappingRepository $mappings,
        private DocumentRepository $documents,
        private DocumentStorage $storage,
        private RemoteDocumentSource $source,
        private ContentTypeDetector $contentTypes,
        private SourceAccess $access,
        private DocumentRegistrar $registrar,
        private RemoteDocumentRemover $remover,
        private DocumentProcessingQueue $processingQueue,
        private IdGenerator $ids,
        private TransactionRunner $transactions,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws RemoteSourceUnavailable
     */
    public function __invoke(ImportRemoteFile $message): void
    {
        $tracked = $this->trackedFiles->ofId(new TrackedRemoteFileId($message->trackedFileId));
        // Mensaje repetido u obsoleto: ya se resolvió o se dejó de seguir.
        if (null === $tracked || !$tracked->needsImport()) {
            return;
        }
        // Pausada o suspendida: sigue pendiente hasta que se reanude.
        $mapping = $this->mappings->ofId($tracked->mappingId());
        if (null === $mapping || !$mapping->isSyncable()) {
            return;
        }

        $owner = $this->access->authorizedOwner($mapping);
        if (null === $owner) {
            $this->suspend($mapping, $message);

            return;
        }

        try {
            $connection = $this->access->connection($mapping->connectionId());
        } catch (SourceConnectionNotFound|InactiveSourceConnection $e) {
            $this->markFailed($tracked, $e->getMessage());

            return;
        }

        $path = tempnam(sys_get_temp_dir(), 'kerno-import-');
        if (false === $path) {
            throw new \RuntimeException('No se puede crear un archivo temporal para la importación.');
        }

        try {
            $this->downloadAndImport($tracked, $mapping, $owner, $connection, $message, $path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function downloadAndImport(TrackedRemoteFile $tracked, FolderDepartmentMapping $mapping, SecurityContext $owner, SourceConnection $connection, ImportRemoteFile $message, string $path): void
    {
        $exportFormat = null === $message->exportFormat ? null : DocumentFormat::from($message->exportFormat);
        $remote = new RemoteFile(
            $tracked->externalId(),
            $tracked->remoteName(),
            $tracked->remoteMimeType(),
            $tracked->remoteSizeBytes(),
            $tracked->remoteFingerprint(),
            $tracked->remoteModifiedAt(),
            $exportFormat,
        );

        try {
            $this->source->download($connection, $remote, $path, Document::MAX_SIZE_BYTES);
        } catch (RemoteFileTooLarge $e) {
            $status = $e->isExport ? TrackedFileStatus::SkippedExportTooLarge : TrackedFileStatus::SkippedTooLarge;
            $this->skip($tracked, $mapping, $owner, $message, new ImportSkip($status, $e->getMessage()));

            return;
        } catch (RemoteFileNotFound|RemoteAccessDenied $e) {
            $this->markFailed($tracked, $e->getMessage());

            return;
        }

        $mimeType = $this->contentTypes->detect($path);
        $format = DocumentFormat::tryFromMimeType($mimeType);
        if (null === $format) {
            $this->skip($tracked, $mapping, $owner, $message, new ImportSkip(
                TrackedFileStatus::SkippedUnsupported,
                \sprintf('El contenido descargado es de tipo %s, que no se admite.', $mimeType),
            ));

            return;
        }

        clearstatcache(true, $path);
        $size = filesize($path);
        $hash = hash_file('sha256', $path);
        if (false === $size || false === $hash) {
            throw new \RuntimeException('No se puede leer el archivo descargado.');
        }
        $contentHash = new ContentHash($hash);
        $fileName = self::documentFileName($tracked->remoteName(), $format, null !== $exportFormat);

        $current = $this->currentDocument($tracked);
        if (null !== $current && $current->format() === $format) {
            $this->update($tracked, $mapping, $owner, $message, $current, $path, $contentHash, $size, $fileName);

            return;
        }

        $existing = $this->documents->activeIdWithHash($mapping->departmentId(), $contentHash);
        if (null !== $existing && (null === $current || !$existing->equals($current->id()))) {
            $this->markDuplicate($tracked, $mapping, $owner, $message, $existing, $contentHash);

            return;
        }

        $this->register($tracked, $mapping, $owner, $message, $connection->provider()->documentSource(), $current, $path, $mimeType, $contentHash, $fileName);
    }

    /**
     * Mismo documento: solo cambió el nombre, solo la huella o el contenido.
     */
    private function update(TrackedRemoteFile $tracked, FolderDepartmentMapping $mapping, SecurityContext $owner, ImportRemoteFile $message, Document $document, string $path, ContentHash $contentHash, int $size, FileName $fileName): void
    {
        $contentChanged = !$document->contentHash()->equals($contentHash);
        if ($contentChanged) {
            $existing = $this->documents->activeIdWithHash($mapping->departmentId(), $contentHash);
            if (null !== $existing && !$existing->equals($document->id())) {
                $this->markDuplicate($tracked, $mapping, $owner, $message, $existing, $contentHash);

                return;
            }

            // Antes de la transacción, como en DocumentRegistrar. Si después
            // falla, el original ya tiene el contenido nuevo y el documento
            // el hash anterior: el archivo sigue pendiente y el siguiente
            // intento lo corrige.
            $this->storage->store($document->storageKey(), $path);
        }

        $this->transactions->run(function () use ($tracked, $mapping, $owner, $message, $document, $contentHash, $size, $fileName, $contentChanged): void {
            $now = $this->clock->now();
            $previousHash = $document->contentHash();
            $previousName = $document->fileName();
            $renamed = $previousName->value !== $fileName->value;

            if ($contentChanged) {
                $document->replaceContent($contentHash, $size, $now, $fileName);
            } else {
                $document->rename($fileName, $now);
            }
            if ($contentChanged || $renamed) {
                $this->documents->save($document);
            }
            $tracked->markImported($document->id(), $contentHash, $now);
            $this->trackedFiles->save($tracked);

            if (!$contentChanged && !$renamed) {
                return;
            }
            $this->events->publish(new RemoteDocumentContentReplaced(
                $owner,
                $document->id()->value,
                $document->departmentId()->value,
                $mapping->id()->value,
                $tracked->externalId()->value,
                $document->fileName()->value,
                $renamed ? $previousName->value : null,
                $previousHash->value,
                $contentHash->value,
                $document->sizeBytes(),
                $document->generation(),
                $message->trigger,
                $now,
            ));
            $this->processingQueue->enqueue(new ProcessDocument($document->id()->value, $owner->userId, $document->generation()));
        });
    }

    /**
     * Documento nuevo. Si el archivo ya tenía uno con otro formato, ese se
     * borra antes en la misma transacción: el índice único (departamento,
     * origen, id externo) solo admite un documento no borrado.
     */
    private function register(TrackedRemoteFile $tracked, FolderDepartmentMapping $mapping, SecurityContext $owner, ImportRemoteFile $message, DocumentSource $source, ?Document $current, string $path, string $mimeType, ContentHash $contentHash, FileName $fileName): void
    {
        try {
            $replaced = $this->transactions->run(function () use ($tracked, $mapping, $owner, $message, $source, $current, $path, $mimeType, $contentHash, $fileName): ?Document {
                $now = $this->clock->now();
                $replaced = null === $current ? null : $this->remover->remove(
                    $current->id(),
                    $mapping,
                    $tracked->externalId(),
                    RemoteDocumentRemoved::FORMAT_CHANGED,
                    $owner,
                    SyncTrigger::from($message->trigger),
                    $now,
                );

                $document = $this->registrar->register(new NewDocumentFile(
                    $owner,
                    $this->ids->next(),
                    $mapping->departmentId()->value,
                    $path,
                    $fileName->value,
                    $mimeType,
                    $source,
                    $tracked->externalId()->value,
                ));
                $tracked->markImported($document->id(), $contentHash, $now);
                $this->trackedFiles->save($tracked);

                return $replaced;
            });
        } catch (DuplicateDocument $e) {
            // Otro documento con el mismo contenido se registró entre la
            // comprobación y el registro.
            $this->markDuplicate($tracked, $mapping, $owner, $message, $e->existingId, $contentHash);

            return;
        }

        if (null !== $replaced) {
            $this->remover->deleteFiles($replaced);
        }
    }

    private function markDuplicate(TrackedRemoteFile $tracked, FolderDepartmentMapping $mapping, SecurityContext $owner, ImportRemoteFile $message, DocumentId $existing, ContentHash $contentHash): void
    {
        $this->resolve($tracked, $mapping, $owner, $message, fn (\DateTimeImmutable $now): ?DocumentId => $tracked->markDuplicate($existing, $contentHash, $now));
    }

    private function skip(TrackedRemoteFile $tracked, FolderDepartmentMapping $mapping, SecurityContext $owner, ImportRemoteFile $message, ImportSkip $skip): void
    {
        $this->resolve($tracked, $mapping, $owner, $message, fn (\DateTimeImmutable $now): ?DocumentId => $tracked->markSkipped($skip, $now));
    }

    /**
     * Resuelve el archivo sin documento propio y borra el que tenía.
     *
     * @param \Closure(\DateTimeImmutable): ?DocumentId $resolution
     */
    private function resolve(TrackedRemoteFile $tracked, FolderDepartmentMapping $mapping, SecurityContext $owner, ImportRemoteFile $message, \Closure $resolution): void
    {
        $removed = $this->transactions->run(function () use ($tracked, $mapping, $owner, $message, $resolution): ?Document {
            $now = $this->clock->now();
            $released = $resolution($now);
            $this->trackedFiles->save($tracked);

            return null === $released ? null : $this->remover->remove(
                $released,
                $mapping,
                $tracked->externalId(),
                RemoteDocumentRemoved::NO_LONGER_IMPORTABLE,
                $owner,
                SyncTrigger::from($message->trigger),
                $now,
            );
        });

        if (null !== $removed) {
            $this->remover->deleteFiles($removed);
        }
    }

    private function markFailed(TrackedRemoteFile $tracked, string $detail): void
    {
        $this->transactions->run(function () use ($tracked, $detail): void {
            $tracked->markImportFailed($detail, $this->clock->now());
            $this->trackedFiles->save($tracked);
        });
    }

    private function suspend(FolderDepartmentMapping $mapping, ImportRemoteFile $message): void
    {
        $this->transactions->run(function () use ($mapping, $message): void {
            $now = $this->clock->now();
            $mapping->suspend(SuspensionReason::OwnerNotAuthorized, $now);
            $this->mappings->save($mapping);
            $this->events->publish(new FolderMappingSuspended(
                $mapping->id()->value,
                $mapping->departmentId()->value,
                $mapping->ownerId()->value,
                SuspensionReason::OwnerNotAuthorized->value,
                $message->syncRunId,
                $message->trigger,
                $now,
            ));
        });
    }

    private function currentDocument(TrackedRemoteFile $tracked): ?Document
    {
        $id = $tracked->documentId();
        $document = null === $id ? null : $this->documents->ofId($id);

        return null === $document || $document->isDeleted() ? null : $document;
    }

    /**
     * Un archivo exportado ("Propuesta Acme") recibe la extensión de su
     * formato, para mostrarlo y citarlo como lo que es.
     */
    private static function documentFileName(FileName $remoteName, DocumentFormat $format, bool $exported): FileName
    {
        if (!$exported || $remoteName->extension() === $format->extension()) {
            return $remoteName;
        }

        return new FileName($remoteName->value.'.'.$format->extension());
    }
}
