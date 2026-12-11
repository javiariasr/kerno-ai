<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;

/**
 * Vincula una carpeta remota con un departamento: todo archivo bajo ella, en
 * cualquier nivel, se importa a ese departamento. El departamento no cambia
 * nunca; para moverla se desvincula y se vuelve a vincular.
 *
 * linkedBy es quien la creó y no cambia. owner es el usuario en cuyo nombre
 * se sincroniza y se registran los documentos (D13): al principio es
 * linkedBy, y otro manager del departamento puede asumirla (adopt()).
 *
 * lastSyncStatus es el resultado de la última sincronización terminada;
 * lastSyncedAt, el final de la última que terminó bien.
 */
final class FolderDepartmentMapping
{
    private string $remoteFolderName;
    private ?RemoteId $remoteDriveId;
    private SourceUserId $ownerId;
    private MappingStatus $status;
    private ?SuspensionReason $suspensionReason = null;
    private ?\DateTimeImmutable $lastSyncedAt = null;
    private ?SyncRunStatus $lastSyncStatus = null;
    private \DateTimeImmutable $updatedAt;

    /**
     * @phpstan-ignore property.onlyWritten
     */
    private int $version = 1;

    private function __construct(
        private readonly FolderMappingId $id,
        private readonly SourceConnectionId $connectionId,
        private readonly RemoteId $remoteFolderId,
        RemoteFolder $folder,
        private readonly OwningDepartmentId $departmentId,
        private readonly SourceUserId $linkedBy,
        private readonly \DateTimeImmutable $createdAt,
    ) {
        $this->remoteFolderName = $folder->name;
        $this->remoteDriveId = $folder->driveId;
        $this->ownerId = $linkedBy;
        $this->status = MappingStatus::Active;
        $this->updatedAt = $createdAt;
    }

    public static function link(
        FolderMappingId $id,
        SourceConnectionId $connectionId,
        RemoteFolder $folder,
        OwningDepartmentId $departmentId,
        SourceUserId $linkedBy,
        \DateTimeImmutable $now,
    ): self {
        return new self($id, $connectionId, $folder->id, $folder, $departmentId, $linkedBy, $now);
    }

    /**
     * Idempotente sobre una vinculación ya pausada.
     */
    public function pause(\DateTimeImmutable $now): void
    {
        if (MappingStatus::Paused === $this->status) {
            return;
        }
        if (MappingStatus::Active !== $this->status) {
            throw InvalidSourceTransition::ofMapping($this->id, $this->status, 'pause');
        }

        $this->status = MappingStatus::Paused;
        $this->updatedAt = $now;
    }

    /**
     * Una vinculación suspendida no se reanuda: hay que asumirla.
     */
    public function resume(\DateTimeImmutable $now): void
    {
        if (MappingStatus::Active === $this->status) {
            return;
        }
        if (MappingStatus::Paused !== $this->status) {
            throw InvalidSourceTransition::ofMapping($this->id, $this->status, 'resume');
        }

        $this->status = MappingStatus::Active;
        $this->updatedAt = $now;
    }

    public function suspend(SuspensionReason $reason, \DateTimeImmutable $now): void
    {
        if (MappingStatus::Suspended === $this->status && $reason === $this->suspensionReason) {
            return;
        }

        $this->status = MappingStatus::Suspended;
        $this->suspensionReason = $reason;
        $this->updatedAt = $now;
    }

    /**
     * Otro manager del departamento pasa a ser el propietario. Quien llama
     * comprueba sus permisos. Una vinculación suspendida vuelve a estar
     * activa; una pausada sigue pausada.
     */
    public function adopt(SourceUserId $newOwner, \DateTimeImmutable $now): void
    {
        if (MappingStatus::Suspended !== $this->status && $newOwner->equals($this->ownerId)) {
            return;
        }

        $this->ownerId = $newOwner;
        if (MappingStatus::Suspended === $this->status) {
            $this->status = MappingStatus::Active;
            $this->suspensionReason = null;
        }
        $this->updatedAt = $now;
    }

    /**
     * Actualiza el nombre y la unidad de la carpeta si cambiaron en el
     * proveedor.
     */
    public function refreshFolder(RemoteFolder $folder, \DateTimeImmutable $now): void
    {
        if (!$folder->id->equals($this->remoteFolderId)) {
            throw InvalidRemoteReference::folderMismatch($this->remoteFolderId, $folder->id);
        }
        if ($folder->name === $this->remoteFolderName && self::sameDrive($folder->driveId, $this->remoteDriveId)) {
            return;
        }

        $this->remoteFolderName = $folder->name;
        $this->remoteDriveId = $folder->driveId;
        $this->updatedAt = $now;
    }

    public function recordSyncResult(SourceSyncRun $run): void
    {
        $finishedAt = $run->finishedAt();
        if (!$run->mappingId()->equals($this->id) || null === $finishedAt) {
            throw InvalidSourceTransition::ofMapping($this->id, $this->status, 'record_sync_result');
        }

        $this->lastSyncStatus = $run->status();
        if (SyncRunStatus::Succeeded === $run->status()) {
            $this->lastSyncedAt = $finishedAt;
        }
        $this->updatedAt = $finishedAt;
    }

    public function isSyncable(): bool
    {
        return MappingStatus::Active === $this->status;
    }

    public function isOwnedBy(SourceUserId $userId): bool
    {
        return $userId->equals($this->ownerId);
    }

    public function id(): FolderMappingId
    {
        return $this->id;
    }

    public function connectionId(): SourceConnectionId
    {
        return $this->connectionId;
    }

    public function remoteFolderId(): RemoteId
    {
        return $this->remoteFolderId;
    }

    public function remoteFolderName(): string
    {
        return $this->remoteFolderName;
    }

    public function remoteDriveId(): ?RemoteId
    {
        return $this->remoteDriveId;
    }

    public function departmentId(): OwningDepartmentId
    {
        return $this->departmentId;
    }

    public function linkedBy(): SourceUserId
    {
        return $this->linkedBy;
    }

    public function ownerId(): SourceUserId
    {
        return $this->ownerId;
    }

    public function status(): MappingStatus
    {
        return $this->status;
    }

    public function suspensionReason(): ?SuspensionReason
    {
        return $this->suspensionReason;
    }

    public function lastSyncedAt(): ?\DateTimeImmutable
    {
        return $this->lastSyncedAt;
    }

    public function lastSyncStatus(): ?SyncRunStatus
    {
        return $this->lastSyncStatus;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private static function sameDrive(?RemoteId $a, ?RemoteId $b): bool
    {
        return null === $a ? null === $b : (null !== $b && $a->equals($b));
    }
}
