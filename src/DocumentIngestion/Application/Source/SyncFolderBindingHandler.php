<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Event\FolderMappingSuspended;
use App\DocumentIngestion\Application\Event\RemoteDocumentRemoved;
use App\DocumentIngestion\Application\Event\SourceSyncCompleted;
use App\DocumentIngestion\Application\Event\SourceSyncFailed;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Source\Exception\InactiveSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionNotFound;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMappingRepository;
use App\DocumentIngestion\Domain\Source\RemoteDocumentSource;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFolder;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceSyncRun;
use App\DocumentIngestion\Domain\Source\SourceSyncRunRepository;
use App\DocumentIngestion\Domain\Source\SuspensionReason;
use App\DocumentIngestion\Domain\Source\SyncCounters;
use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFile;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileId;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileRepository;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Application\Id\IdGenerator;
use App\Shared\Application\Transaction\TransactionRunner;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Escaneo de una vinculación, sin una transacción que lo envuelva: las
 * llamadas al proveedor quedan fuera y cada lote de cambios se confirma en
 * su propia transacción corta (TransactionRunner).
 *
 * 1. El propietario (D13) debe seguir autorizado; si no, la vinculación se
 *    suspende y no se hace nada más.
 * 2. Primero se obtiene el listado completo. Si falla en cualquier punto,
 *    la ejecución termina en failed sin tocar nada (D19).
 * 3. Cada archivo listado se registra (discover/observe, D16) y los que
 *    pasan a pending se envían a ImportRemoteFile (D23).
 * 4. Solo con el listado completo se borran los archivos seguidos que ya no
 *    están, con sus documentos.
 * 5. Los duplicados cuyo original ya no existe se vuelven a importar.
 *
 * Los archivos del almacenamiento se borran después de confirmar cada
 * transacción.
 */
#[AsMessageHandler(bus: 'ingestion.bus')]
final readonly class SyncFolderBindingHandler
{
    /**
     * Un archivo pendiente desde hace más tiempo se vuelve a enviar: su
     * mensaje de importación se perdió.
     */
    public const int PENDING_REQUEUE_SECONDS = 3600;

    private const int BATCH_SIZE = 100;

    public function __construct(
        private SourceSyncRunRepository $runs,
        private FolderDepartmentMappingRepository $mappings,
        private TrackedRemoteFileRepository $trackedFiles,
        private DocumentRepository $documents,
        private RemoteDocumentSource $source,
        private SourceAccess $access,
        private RemoteDocumentRemover $remover,
        private SourceSyncQueue $queue,
        private IdGenerator $ids,
        private TransactionRunner $transactions,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(SyncFolderBinding $message): void
    {
        $run = $this->runs->ofId(new SyncRunId($message->syncRunId));
        // Mensaje repetido, o ejecución abandonada y cerrada entretanto.
        if (null === $run || SyncRunStatus::Queued !== $run->status()) {
            return;
        }
        $mapping = $this->mappings->ofId($run->mappingId());
        if (null === $mapping) {
            return;
        }
        if (!$mapping->isSyncable()) {
            $this->fail($run, $mapping, null, \sprintf('La vinculación está en estado %s.', $mapping->status()->value), null);

            return;
        }

        $owner = $this->access->authorizedOwner($mapping);
        if (null === $owner) {
            $this->suspend($run, $mapping);

            return;
        }

        try {
            $connection = $this->access->connection($mapping->connectionId());
        } catch (SourceConnectionNotFound|InactiveSourceConnection $e) {
            $this->fail($run, $mapping, $owner, $e->getMessage(), null);

            return;
        }

        $this->transactions->run(function () use ($run): void {
            $run->start($this->clock->now());
            $this->runs->save($run);
        });

        $listing = $this->list($run, $mapping, $owner, $connection);
        if (null === $listing) {
            return;
        }
        [$folder, $files] = $listing;

        $tally = new SyncTally(seen: \count($files));
        try {
            $seen = $this->observe($run, $mapping, $owner, $files, $tally);
            $this->removeMissing($run, $mapping, $owner, $seen, $tally);
            $this->requeueOrphanedDuplicates($run, $mapping, $seen, $files, $tally);
        } catch (\Throwable $e) {
            $this->fail($run, $mapping, $owner, 'La sincronización se interrumpió: '.$e->getMessage(), $tally->counters());

            throw $e;
        }

        $this->succeed($run, $mapping, $owner, $folder, $tally->counters());
    }

    /**
     * @return array{RemoteFolder, array<string, RemoteFile>}|null null si el listado no se completó
     */
    private function list(SourceSyncRun $run, FolderDepartmentMapping $mapping, SecurityContext $owner, SourceConnection $connection): ?array
    {
        try {
            $folder = $this->source->describeFolder($connection, $mapping->remoteFolderId());
            $files = [];
            foreach ($this->source->listFilesRecursively($connection, $mapping->remoteFolderId()) as $file) {
                $files[$file->id->value] = $file;
            }

            return [$folder, $files];
        } catch (RemoteAccessDenied|RemoteSourceUnavailable $e) {
            $this->fail($run, $mapping, $owner, 'No se pudo listar la carpeta: '.$e->getMessage(), null);

            return null;
        } catch (\Throwable $e) {
            $this->fail($run, $mapping, $owner, 'No se pudo listar la carpeta: error inesperado.', null);

            throw $e;
        }
    }

    /**
     * @param array<string, RemoteFile> $files
     *
     * @return array<string, TrackedRemoteFile> archivos seguidos vistos en este escaneo, por id remoto
     */
    private function observe(SourceSyncRun $run, FolderDepartmentMapping $mapping, SecurityContext $owner, array $files, SyncTally $tally): array
    {
        $known = [];
        foreach ($this->trackedFiles->ofMapping($mapping->id()) as $tracked) {
            $known[$tracked->externalId()->value] = $tracked;
        }

        $seen = [];
        foreach (array_chunk($files, self::BATCH_SIZE, true) as $batch) {
            $removed = $this->transactions->run(function () use ($batch, $known, $run, $mapping, $owner, $tally, &$seen): array {
                $now = $this->clock->now();
                $removed = [];
                foreach ($batch as $externalId => $file) {
                    $tracked = $known[$externalId] ?? null;
                    if (null === $tracked) {
                        $tracked = TrackedRemoteFile::discover(new TrackedRemoteFileId($this->ids->next()), $mapping->id(), $file, $run->id(), $now);
                        ++$tally->new;
                        $enqueue = $tracked->needsImport();
                    } else {
                        $wasPending = $tracked->needsImport();
                        $pendingSince = $tracked->updatedAt();
                        $released = $tracked->observe($file, $run->id(), $now);
                        if (null !== $released) {
                            $removed[] = $this->remover->remove($released, $mapping, $file->id, RemoteDocumentRemoved::NO_LONGER_IMPORTABLE, $owner, $run->trigger(), $now);
                        }
                        $enqueue = $tracked->needsImport()
                            && (!$wasPending || $now->getTimestamp() - $pendingSince->getTimestamp() >= self::PENDING_REQUEUE_SECONDS);
                        $tracked->needsImport() && !$wasPending ? ++$tally->changed : ++$tally->unchanged;
                    }
                    if ($tracked->status()->isSkipped()) {
                        ++$tally->skipped;
                    }

                    $this->trackedFiles->save($tracked);
                    if ($enqueue) {
                        $this->enqueueImport($tracked, $run, $file);
                    }
                    $seen[$externalId] = $tracked;
                }

                return array_values(array_filter($removed));
            });
            $this->remover->deleteFiles(...$removed);
        }

        return $seen;
    }

    /**
     * Solo se llega aquí con el listado completo (D19).
     *
     * @param array<string, TrackedRemoteFile> $seen
     */
    private function removeMissing(SourceSyncRun $run, FolderDepartmentMapping $mapping, SecurityContext $owner, array $seen, SyncTally $tally): void
    {
        $missing = array_filter(
            $this->trackedFiles->ofMapping($mapping->id()),
            static fn (TrackedRemoteFile $tracked): bool => !isset($seen[$tracked->externalId()->value]),
        );

        foreach (array_chunk($missing, self::BATCH_SIZE) as $batch) {
            $removed = $this->transactions->run(function () use ($batch, $run, $mapping, $owner, $tally): array {
                $now = $this->clock->now();
                $removed = [];
                foreach ($batch as $tracked) {
                    $documentId = $tracked->documentId();
                    if (null !== $documentId) {
                        $removed[] = $this->remover->remove($documentId, $mapping, $tracked->externalId(), RemoteDocumentRemoved::DELETED_AT_SOURCE, $owner, $run->trigger(), $now);
                    }
                    $this->trackedFiles->remove($tracked);
                    ++$tally->removed;
                }

                return array_values(array_filter($removed));
            });
            $this->remover->deleteFiles(...$removed);
        }
    }

    /**
     * Un duplicado se importa en cuanto el documento con su contenido deja
     * de existir (se borró en el origen o a mano).
     *
     * @param array<string, TrackedRemoteFile> $seen
     * @param array<string, RemoteFile>        $files
     */
    private function requeueOrphanedDuplicates(SourceSyncRun $run, FolderDepartmentMapping $mapping, array $seen, array $files, SyncTally $tally): void
    {
        $duplicates = array_filter($seen, static fn (TrackedRemoteFile $tracked): bool => TrackedFileStatus::Duplicate === $tracked->status());
        foreach (array_chunk($duplicates, self::BATCH_SIZE) as $batch) {
            $this->transactions->run(function () use ($batch, $files, $run, $mapping, $tally): void {
                foreach ($batch as $tracked) {
                    $hash = $tracked->contentHash();
                    if (null !== $hash && null !== $this->documents->activeIdWithHash($mapping->departmentId(), $hash)) {
                        ++$tally->duplicates;

                        continue;
                    }

                    $tracked->requeue($this->clock->now());
                    $this->trackedFiles->save($tracked);
                    $this->enqueueImport($tracked, $run, $files[$tracked->externalId()->value] ?? null);
                }
            });
        }
    }

    private function enqueueImport(TrackedRemoteFile $tracked, SourceSyncRun $run, ?RemoteFile $file): void
    {
        $this->queue->enqueueImport(new ImportRemoteFile(
            $tracked->id()->value,
            $run->id()->value,
            $run->trigger()->value,
            $file?->exportFormat?->value,
        ));
    }

    private function succeed(SourceSyncRun $run, FolderDepartmentMapping $mapping, SecurityContext $owner, RemoteFolder $folder, SyncCounters $counters): void
    {
        $this->transactions->run(function () use ($run, $mapping, $owner, $folder, $counters): void {
            $now = $this->clock->now();
            $run->succeed($counters, $now);
            $this->runs->save($run);
            $mapping->refreshFolder($folder, $now);
            $mapping->recordSyncResult($run);
            $this->mappings->save($mapping);

            $this->events->publish(new SourceSyncCompleted(
                $owner,
                $run->id()->value,
                $mapping->id()->value,
                $mapping->departmentId()->value,
                $run->trigger()->value,
                $run->requestedBy()?->value,
                $counters->seen,
                $counters->new,
                $counters->changed,
                $counters->unchanged,
                $counters->removed,
                $counters->skipped,
                $counters->duplicates,
                $now,
            ));
        });
    }

    private function fail(SourceSyncRun $run, FolderDepartmentMapping $mapping, ?SecurityContext $actor, string $error, ?SyncCounters $counters): void
    {
        $this->transactions->run(function () use ($run, $mapping, $actor, $error, $counters): void {
            $now = $this->clock->now();
            $run->fail($error, $counters, $now);
            $this->runs->save($run);
            $mapping->recordSyncResult($run);
            $this->mappings->save($mapping);

            $this->events->publish(self::failed($run, $mapping, $actor, $error, $now));
        });
    }

    private function suspend(SourceSyncRun $run, FolderDepartmentMapping $mapping): void
    {
        $this->transactions->run(function () use ($run, $mapping): void {
            $now = $this->clock->now();
            $error = \sprintf('El propietario %s ya no puede gestionar el departamento: la vinculación queda suspendida.', $mapping->ownerId());
            $mapping->suspend(SuspensionReason::OwnerNotAuthorized, $now);
            $run->fail($error, null, $now);
            $this->runs->save($run);
            $mapping->recordSyncResult($run);
            $this->mappings->save($mapping);

            $this->events->publish(
                new FolderMappingSuspended(
                    $mapping->id()->value,
                    $mapping->departmentId()->value,
                    $mapping->ownerId()->value,
                    SuspensionReason::OwnerNotAuthorized->value,
                    $run->id()->value,
                    $run->trigger()->value,
                    $now,
                ),
                self::failed($run, $mapping, null, $error, $now),
            );
        });
    }

    private static function failed(SourceSyncRun $run, FolderDepartmentMapping $mapping, ?SecurityContext $actor, string $error, \DateTimeImmutable $now): SourceSyncFailed
    {
        return new SourceSyncFailed(
            $actor,
            $run->id()->value,
            $mapping->id()->value,
            $mapping->departmentId()->value,
            $run->trigger()->value,
            $run->requestedBy()?->value,
            $error,
            $now,
        );
    }
}
