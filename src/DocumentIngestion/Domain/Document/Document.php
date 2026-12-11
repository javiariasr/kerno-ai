<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

use App\DocumentIngestion\Domain\Document\Exception\InvalidDocumentSize;
use App\DocumentIngestion\Domain\Document\Exception\InvalidIndexingResult;
use App\DocumentIngestion\Domain\Document\Exception\InvalidStatusTransition;
use App\DocumentIngestion\Domain\Storage\Exception\InvalidStorageKey;
use App\DocumentIngestion\Domain\Storage\StorageKey;

/**
 * Registro de control de un archivo ingerido y de su ciclo de vida
 * (DocumentStatus). El departamento no cambia nunca: mover un documento de
 * departamento es borrarlo y volver a subirlo.
 *
 * attempts cuenta cada vez que empieza un procesamiento (incluidos los
 * reintentos de Messenger). generation cambia con cada reintento o
 * reprocesado pedido por un usuario; el mensaje de procesamiento la lleva
 * para que el worker descarte los mensajes de una generación anterior.
 */
final class Document
{
    public const int MAX_SIZE_BYTES = 50 * 1024 * 1024;
    private const int FAILURE_DETAIL_MAX_LENGTH = 1000;

    private DocumentStatus $status;
    private ?FailureReason $failureReason = null;
    private ?string $failureDetail = null;
    private int $attempts = 0;
    private int $generation = 1;
    private ?int $pageCount = null;
    private int $chunkCount = 0;
    private ?string $embeddingModel = null;
    private ?\DateTimeImmutable $processingStartedAt = null;
    private ?\DateTimeImmutable $lastIndexedAt = null;
    private ?\DateTimeImmutable $deletedAt = null;
    private \DateTimeImmutable $updatedAt;

    /**
     * Bloqueo optimista: lo incrementa la persistencia en cada escritura para
     * que un cambio de la web (borrar, reprocesar) y uno del worker sobre el
     * mismo documento no se pisen. El dominio no lo lee.
     *
     * @phpstan-ignore property.onlyWritten
     */
    private int $version = 1;

    private function __construct(
        private readonly DocumentId $id,
        private readonly OwningDepartmentId $departmentId,
        private readonly DocumentSource $source,
        private readonly ?string $externalId,
        private readonly FileName $fileName,
        private readonly DocumentFormat $format,
        private readonly int $sizeBytes,
        private readonly ContentHash $contentHash,
        private readonly StorageKey $storageKey,
        private readonly UploaderId $uploadedBy,
        private readonly \DateTimeImmutable $uploadedAt,
    ) {
        $this->status = DocumentStatus::Pending;
        $this->updatedAt = $uploadedAt;
    }

    public static function upload(
        DocumentId $id,
        OwningDepartmentId $departmentId,
        UploaderId $uploadedBy,
        FileName $fileName,
        DocumentFormat $format,
        int $sizeBytes,
        ContentHash $contentHash,
        StorageKey $storageKey,
        \DateTimeImmutable $now,
    ): self {
        if ($sizeBytes <= 0) {
            throw InvalidDocumentSize::empty();
        }
        if ($sizeBytes > self::MAX_SIZE_BYTES) {
            throw InvalidDocumentSize::tooLarge($sizeBytes, self::MAX_SIZE_BYTES);
        }
        if (!$storageKey->belongsTo($departmentId, $id)) {
            throw InvalidStorageKey::notOwnedBy($storageKey, $departmentId, $id);
        }

        return new self($id, $departmentId, DocumentSource::Upload, null, $fileName, $format, $sizeBytes, $contentHash, $storageKey, $uploadedBy, $now);
    }

    public function startExtraction(\DateTimeImmutable $now): void
    {
        $this->transitionTo(DocumentStatus::Extracting, $now);
        ++$this->attempts;
        $this->processingStartedAt = $now;
    }

    /**
     * @param int|null $pageCount null en formatos sin páginas (DOCX)
     */
    public function startEmbedding(?int $pageCount, \DateTimeImmutable $now): void
    {
        if (null !== $pageCount && $pageCount < 0) {
            throw InvalidIndexingResult::invalidPageCount($pageCount);
        }

        $this->transitionTo(DocumentStatus::Embedding, $now);
        $this->pageCount = $pageCount;
    }

    public function markIndexed(int $chunkCount, string $embeddingModel, \DateTimeImmutable $now): void
    {
        if ($chunkCount < 1) {
            throw InvalidIndexingResult::noChunks();
        }
        if ('' === trim($embeddingModel)) {
            throw InvalidIndexingResult::emptyModel();
        }

        $this->transitionTo(DocumentStatus::Indexed, $now);
        $this->chunkCount = $chunkCount;
        $this->embeddingModel = $embeddingModel;
        $this->lastIndexedAt = $now;
    }

    public function fail(FailureReason $reason, string $detail, \DateTimeImmutable $now): void
    {
        $this->transitionTo(DocumentStatus::Failed, $now);
        $this->failureReason = $reason;
        $detail = trim($detail);
        $this->failureDetail = '' === $detail ? null : mb_substr($detail, 0, self::FAILURE_DETAIL_MAX_LENGTH);
    }

    /**
     * Vuelve a poner en cola un documento fallido (reintento) o ya indexado
     * (reprocesado). Los fragmentos de un documento indexado se mantienen
     * hasta que el nuevo procesamiento los sustituye.
     */
    public function requestReprocess(\DateTimeImmutable $now): void
    {
        $this->transitionTo(DocumentStatus::Pending, $now);
        ++$this->generation;
        $this->failureReason = null;
        $this->failureDetail = null;
    }

    /**
     * Idempotente: borrar un documento ya borrado no hace nada (doble envío
     * del formulario). Quien lo llama elimina los fragmentos y el archivo.
     */
    public function delete(\DateTimeImmutable $now): void
    {
        if (DocumentStatus::Deleted === $this->status) {
            return;
        }

        $this->transitionTo(DocumentStatus::Deleted, $now);
        $this->chunkCount = 0;
        $this->deletedAt = $now;
    }

    public function isDeleted(): bool
    {
        return DocumentStatus::Deleted === $this->status;
    }

    public function isGeneration(int $generation): bool
    {
        return $generation === $this->generation;
    }

    public function id(): DocumentId
    {
        return $this->id;
    }

    public function departmentId(): OwningDepartmentId
    {
        return $this->departmentId;
    }

    public function source(): DocumentSource
    {
        return $this->source;
    }

    public function externalId(): ?string
    {
        return $this->externalId;
    }

    public function fileName(): FileName
    {
        return $this->fileName;
    }

    public function format(): DocumentFormat
    {
        return $this->format;
    }

    public function sizeBytes(): int
    {
        return $this->sizeBytes;
    }

    public function contentHash(): ContentHash
    {
        return $this->contentHash;
    }

    public function storageKey(): StorageKey
    {
        return $this->storageKey;
    }

    public function uploadedBy(): UploaderId
    {
        return $this->uploadedBy;
    }

    public function uploadedAt(): \DateTimeImmutable
    {
        return $this->uploadedAt;
    }

    public function status(): DocumentStatus
    {
        return $this->status;
    }

    public function failureReason(): ?FailureReason
    {
        return $this->failureReason;
    }

    public function failureDetail(): ?string
    {
        return $this->failureDetail;
    }

    public function attempts(): int
    {
        return $this->attempts;
    }

    public function generation(): int
    {
        return $this->generation;
    }

    public function pageCount(): ?int
    {
        return $this->pageCount;
    }

    public function chunkCount(): int
    {
        return $this->chunkCount;
    }

    public function embeddingModel(): ?string
    {
        return $this->embeddingModel;
    }

    public function processingStartedAt(): ?\DateTimeImmutable
    {
        return $this->processingStartedAt;
    }

    public function lastIndexedAt(): ?\DateTimeImmutable
    {
        return $this->lastIndexedAt;
    }

    public function deletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function transitionTo(DocumentStatus $target, \DateTimeImmutable $now): void
    {
        if (!$this->status->canTransitionTo($target)) {
            throw InvalidStatusTransition::of($this->id, $this->status, $target);
        }

        $this->status = $target;
        $this->updatedAt = $now;
    }
}
