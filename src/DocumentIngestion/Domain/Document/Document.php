<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

use App\DocumentIngestion\Domain\Document\Exception\InvalidDocumentSize;
use App\DocumentIngestion\Domain\Document\Exception\InvalidDocumentSource;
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
 * reprocesado pedido por un usuario, y cuando el archivo cambia de contenido
 * o de nombre en su origen remoto (replaceContent(), rename()); el mensaje de
 * procesamiento la lleva para que el worker descarte los mensajes de una
 * generación anterior.
 */
final class Document
{
    public const int MAX_SIZE_BYTES = 50 * 1024 * 1024;
    public const int EXTERNAL_ID_MAX_LENGTH = 255;
    private const int FAILURE_DETAIL_MAX_LENGTH = 1000;

    private DocumentStatus $status;
    private ?FailureReason $failureReason = null;
    private ?string $failureDetail = null;
    private int $attempts = 0;
    private int $generation = 1;
    private ContentHash $contentHash;
    private int $sizeBytes;
    private FileName $fileName;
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
        FileName $fileName,
        private readonly DocumentFormat $format,
        int $sizeBytes,
        ContentHash $contentHash,
        private readonly StorageKey $storageKey,
        private readonly UploaderId $uploadedBy,
        private readonly \DateTimeImmutable $uploadedAt,
    ) {
        $this->fileName = $fileName;
        $this->sizeBytes = $sizeBytes;
        $this->contentHash = $contentHash;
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
        self::assertValidContent($sizeBytes);
        self::assertStorageKey($storageKey, $departmentId, $id);

        return new self($id, $departmentId, DocumentSource::Upload, null, $fileName, $format, $sizeBytes, $contentHash, $storageKey, $uploadedBy, $now);
    }

    /**
     * Documento importado de un origen remoto. uploadedBy es el propietario
     * de la vinculación (D13); externalId, el id del archivo en el origen.
     */
    public static function import(
        DocumentId $id,
        OwningDepartmentId $departmentId,
        DocumentSource $source,
        string $externalId,
        UploaderId $uploadedBy,
        FileName $fileName,
        DocumentFormat $format,
        int $sizeBytes,
        ContentHash $contentHash,
        StorageKey $storageKey,
        \DateTimeImmutable $now,
    ): self {
        if (DocumentSource::Upload === $source) {
            throw InvalidDocumentSource::uploadIsNotAnImport();
        }
        if ('' === trim($externalId) || \strlen($externalId) > self::EXTERNAL_ID_MAX_LENGTH) {
            throw InvalidDocumentSource::invalidExternalId($externalId);
        }
        self::assertValidContent($sizeBytes);
        self::assertStorageKey($storageKey, $departmentId, $id);

        return new self($id, $departmentId, $source, $externalId, $fileName, $format, $sizeBytes, $contentHash, $storageKey, $uploadedBy, $now);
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
     * El archivo cambió en su origen (D17): mismo documento con otro
     * contenido. Quien llama ya ha sustituido el original en el
     * almacenamiento. El formato no cambia (la ruta del original lo lleva);
     * si cambia, se borra el documento y se importa otro.
     *
     * Admite cualquier estado salvo deleted, también un procesamiento en
     * curso: la nueva generación deja obsoleto ese procesamiento (sus
     * mensajes se descartan y su escritura choca con el bloqueo optimista).
     * Los fragmentos actuales siguen sirviendo hasta que el nuevo
     * procesamiento los sustituye.
     *
     * Si el archivo también cambió de nombre se pasa aquí y no con rename():
     * es un solo cambio en el origen y debe abrir una sola generación.
     */
    public function replaceContent(ContentHash $contentHash, int $sizeBytes, \DateTimeImmutable $now, ?FileName $fileName = null): void
    {
        self::assertValidContent($sizeBytes);
        $this->restartProcessing($now);
        $this->contentHash = $contentHash;
        $this->sizeBytes = $sizeBytes;
        $this->fileName = $fileName ?? $this->fileName;
    }

    /**
     * El archivo cambió de nombre en su origen (D18). El nombre forma parte
     * del texto de cada fragmento y de las citas, así que se vuelve a
     * procesar. Sin cambio de nombre no hace nada.
     */
    public function rename(FileName $fileName, \DateTimeImmutable $now): void
    {
        if ($fileName->value === $this->fileName->value) {
            return;
        }

        $this->restartProcessing($now);
        $this->fileName = $fileName;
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

    private function restartProcessing(\DateTimeImmutable $now): void
    {
        if (DocumentStatus::Deleted === $this->status) {
            throw InvalidStatusTransition::of($this->id, $this->status, DocumentStatus::Pending);
        }

        $this->status = DocumentStatus::Pending;
        ++$this->generation;
        $this->failureReason = null;
        $this->failureDetail = null;
        $this->updatedAt = $now;
    }

    private static function assertValidContent(int $sizeBytes): void
    {
        if ($sizeBytes <= 0) {
            throw InvalidDocumentSize::empty();
        }
        if ($sizeBytes > self::MAX_SIZE_BYTES) {
            throw InvalidDocumentSize::tooLarge($sizeBytes, self::MAX_SIZE_BYTES);
        }
    }

    private static function assertStorageKey(StorageKey $storageKey, OwningDepartmentId $departmentId, DocumentId $id): void
    {
        if (!$storageKey->belongsTo($departmentId, $id)) {
            throw InvalidStorageKey::notOwnedBy($storageKey, $departmentId, $id);
        }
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
