<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;

/**
 * Estado de un archivo remoto dentro de una vinculación (TrackedFileStatus):
 * lo último que se vio de él en el proveedor y qué documento le corresponde.
 *
 * El escaneo llama a discover() o a observe() con los metadatos del listado
 * (D16): si la huella o el nombre cambian, el archivo vuelve a pending y la
 * importación lo descarga. La importación lo resuelve con markImported(),
 * markDuplicate(), markSkipped() o markImportFailed().
 *
 * Los métodos que hacen que el archivo deje de tener documento devuelven el
 * id del documento liberado: quien llama debe borrarlo en la misma
 * transacción. contentHash es el SHA-256 de la última descarga; con él se
 * vuelve a evaluar un duplicado sin descargar el archivo otra vez.
 */
final class TrackedRemoteFile
{
    private const int DETAIL_MAX_LENGTH = 1000;

    private FileName $remoteName;
    private string $remoteMimeType;
    private ?int $remoteSizeBytes;
    private \DateTimeImmutable $remoteModifiedAt;
    private RemoteFingerprint $remoteFingerprint;
    private TrackedFileStatus $status;
    private ?DocumentId $documentId = null;
    private ?DocumentId $duplicateOf = null;
    private ?ContentHash $contentHash = null;
    private ?string $detail = null;
    private \DateTimeImmutable $lastSeenAt;
    private SyncRunId $lastSeenRunId;
    private \DateTimeImmutable $updatedAt;

    /**
     * @phpstan-ignore property.onlyWritten
     */
    private int $version = 1;

    private function __construct(
        private readonly TrackedRemoteFileId $id,
        private readonly FolderMappingId $mappingId,
        private readonly RemoteId $externalId,
        RemoteFile $file,
        SyncRunId $runId,
        private readonly \DateTimeImmutable $firstSeenAt,
    ) {
        $this->remoteName = $file->name;
        $this->remoteMimeType = $file->mimeType;
        $this->remoteSizeBytes = $file->sizeBytes;
        $this->remoteModifiedAt = $file->modifiedAt;
        $this->remoteFingerprint = $file->fingerprint;
        $this->lastSeenAt = $firstSeenAt;
        $this->lastSeenRunId = $runId;
        $this->updatedAt = $firstSeenAt;

        $skip = ImportPolicy::classify($file);
        $this->status = null === $skip ? TrackedFileStatus::Pending : $skip->status;
        $this->detail = $skip?->detail;
    }

    public static function discover(TrackedRemoteFileId $id, FolderMappingId $mappingId, RemoteFile $file, SyncRunId $runId, \DateTimeImmutable $now): self
    {
        return new self($id, $mappingId, $file->id, $file, $runId, $now);
    }

    /**
     * Registra lo visto en un escaneo y decide si hay que volver a
     * importarlo:
     *
     * - importado: si cambió la huella o el nombre (D17, D18);
     * - duplicado u omitido: si cambió la huella;
     * - fallido: siempre (se reintenta en cada escaneo);
     * - pendiente: sigue pendiente;
     * - si ahora no se puede importar (ImportPolicy), pasa a omitido y libera
     *   su documento.
     *
     * @return DocumentId|null documento que deja de corresponder al archivo
     */
    public function observe(RemoteFile $file, SyncRunId $runId, \DateTimeImmutable $now): ?DocumentId
    {
        if (!$file->id->equals($this->externalId)) {
            throw InvalidRemoteReference::externalIdMismatch($this->externalId, $file->id);
        }

        $contentChanged = !$file->fingerprint->equals($this->remoteFingerprint);
        $renamed = $file->name->value !== $this->remoteName->value;
        $metadataChanged = $contentChanged || $renamed
            || $file->mimeType !== $this->remoteMimeType
            || $file->sizeBytes !== $this->remoteSizeBytes
            || $file->modifiedAt != $this->remoteModifiedAt;

        $this->remoteName = $file->name;
        $this->remoteMimeType = $file->mimeType;
        $this->remoteSizeBytes = $file->sizeBytes;
        $this->remoteModifiedAt = $file->modifiedAt;
        $this->remoteFingerprint = $file->fingerprint;
        $this->lastSeenAt = $now;
        $this->lastSeenRunId = $runId;
        if ($metadataChanged) {
            $this->updatedAt = $now;
        }

        $skip = ImportPolicy::classify($file);
        if (null !== $skip) {
            if ($skip->status === $this->status && !$contentChanged) {
                return null;
            }

            return $this->skip($skip, $now);
        }

        // Un archivo ya pendiente no se toca: updatedAt indica desde cuándo
        // espera su importación y permite detectar un mensaje perdido.
        $requeue = match ($this->status) {
            TrackedFileStatus::Pending => false,
            TrackedFileStatus::ImportFailed => true,
            TrackedFileStatus::Tracked => $contentChanged || $renamed,
            TrackedFileStatus::Duplicate,
            TrackedFileStatus::SkippedUnsupported,
            TrackedFileStatus::SkippedTooLarge,
            TrackedFileStatus::SkippedExportTooLarge => $contentChanged,
        };
        if ($requeue) {
            $this->toPending($now);
        }

        return null;
    }

    /**
     * Archivo importado en documentId con ese contenido.
     *
     * @return DocumentId|null el documento anterior, si el archivo pasa a
     *                         otro (cambio de formato)
     */
    public function markImported(DocumentId $documentId, ContentHash $contentHash, \DateTimeImmutable $now): ?DocumentId
    {
        $this->assertPending('mark_imported');
        $previous = null !== $this->documentId && !$this->documentId->equals($documentId) ? $this->documentId : null;

        $this->status = TrackedFileStatus::Tracked;
        $this->documentId = $documentId;
        $this->duplicateOf = null;
        $this->contentHash = $contentHash;
        $this->detail = null;
        $this->updatedAt = $now;

        return $previous;
    }

    /**
     * Su contenido ya existe en otro documento del departamento (D9).
     *
     * @return DocumentId|null documento propio que deja de corresponderle
     */
    public function markDuplicate(DocumentId $existing, ContentHash $contentHash, \DateTimeImmutable $now): ?DocumentId
    {
        $this->assertPending('mark_duplicate');
        $released = $this->documentId;

        $this->status = TrackedFileStatus::Duplicate;
        $this->documentId = null;
        $this->duplicateOf = $existing;
        $this->contentHash = $contentHash;
        $this->detail = null;
        $this->updatedAt = $now;

        return $released;
    }

    /**
     * Omitido por un motivo que solo se conoce al descargar (el límite de
     * exportación, el formato real del contenido).
     *
     * @return DocumentId|null documento que deja de corresponderle
     */
    public function markSkipped(ImportSkip $skip, \DateTimeImmutable $now): ?DocumentId
    {
        $this->assertPending('mark_skipped');

        return $this->skip($skip, $now);
    }

    /**
     * La importación falló tras los reintentos. Si ya tenía documento, lo
     * conserva con el contenido anterior.
     */
    public function markImportFailed(string $detail, \DateTimeImmutable $now): void
    {
        $this->assertPending('mark_import_failed');

        $detail = trim($detail);
        $this->status = TrackedFileStatus::ImportFailed;
        $this->detail = mb_substr('' === $detail ? 'Error desconocido.' : $detail, 0, self::DETAIL_MAX_LENGTH);
        $this->updatedAt = $now;
    }

    /**
     * El documento del que era duplicado ya no existe: hay que importarlo.
     */
    public function requeue(\DateTimeImmutable $now): void
    {
        if (TrackedFileStatus::Duplicate !== $this->status) {
            throw InvalidSourceTransition::ofTrackedFile($this->externalId, $this->status, 'requeue');
        }

        $this->toPending($now);
    }

    public function needsImport(): bool
    {
        return TrackedFileStatus::Pending === $this->status;
    }

    public function wasSeenIn(SyncRunId $runId): bool
    {
        return $runId->equals($this->lastSeenRunId);
    }

    public function id(): TrackedRemoteFileId
    {
        return $this->id;
    }

    public function mappingId(): FolderMappingId
    {
        return $this->mappingId;
    }

    public function externalId(): RemoteId
    {
        return $this->externalId;
    }

    public function remoteName(): FileName
    {
        return $this->remoteName;
    }

    public function remoteMimeType(): string
    {
        return $this->remoteMimeType;
    }

    public function remoteSizeBytes(): ?int
    {
        return $this->remoteSizeBytes;
    }

    public function remoteModifiedAt(): \DateTimeImmutable
    {
        return $this->remoteModifiedAt;
    }

    public function remoteFingerprint(): RemoteFingerprint
    {
        return $this->remoteFingerprint;
    }

    public function status(): TrackedFileStatus
    {
        return $this->status;
    }

    public function documentId(): ?DocumentId
    {
        return $this->documentId;
    }

    public function duplicateOf(): ?DocumentId
    {
        return $this->duplicateOf;
    }

    public function contentHash(): ?ContentHash
    {
        return $this->contentHash;
    }

    public function detail(): ?string
    {
        return $this->detail;
    }

    public function firstSeenAt(): \DateTimeImmutable
    {
        return $this->firstSeenAt;
    }

    public function lastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function lastSeenRunId(): SyncRunId
    {
        return $this->lastSeenRunId;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function skip(ImportSkip $skip, \DateTimeImmutable $now): ?DocumentId
    {
        $released = $this->documentId;

        $this->status = $skip->status;
        $this->documentId = null;
        $this->duplicateOf = null;
        $this->detail = mb_substr($skip->detail, 0, self::DETAIL_MAX_LENGTH);
        $this->updatedAt = $now;

        return $released;
    }

    /**
     * Conserva documentId y el último error: el documento sigue sirviendo
     * su contenido anterior hasta que la importación lo sustituya.
     */
    private function toPending(\DateTimeImmutable $now): void
    {
        $this->status = TrackedFileStatus::Pending;
        $this->duplicateOf = null;
        $this->updatedAt = $now;
    }

    private function assertPending(string $action): void
    {
        if (TrackedFileStatus::Pending !== $this->status) {
            throw InvalidSourceTransition::ofTrackedFile($this->externalId, $this->status, $action);
        }
    }
}
