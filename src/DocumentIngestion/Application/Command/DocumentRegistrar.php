<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\DocumentIngestion\Application\Event\DocumentUploaded;
use App\DocumentIngestion\Application\Processing\DocumentProcessingQueue;
use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Document\DocumentSource;
use App\DocumentIngestion\Domain\Document\Exception\DuplicateDocument;
use App\DocumentIngestion\Domain\Document\Exception\InvalidDocumentSize;
use App\DocumentIngestion\Domain\Document\Exception\UnsupportedDocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Document\UploaderId;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;

/**
 * Registro de un archivo nuevo como documento, común a la subida manual y a
 * la importación desde un origen remoto: validación, deduplicación (D9),
 * copia al almacenamiento del departamento, evento y cola de procesamiento.
 *
 * Debe ejecutarse dentro de una transacción: el documento, el evento (y su
 * auditoría) y el mensaje en cola se confirman juntos.
 */
final readonly class DocumentRegistrar
{
    public function __construct(
        private DocumentRepository $documents,
        private DocumentStorage $storage,
        private DocumentProcessingQueue $queue,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws AccessDenied              si el actor no es manager del departamento (D10, D13)
     * @throws UnsupportedDocumentFormat
     * @throws InvalidDocumentSize
     * @throws DuplicateDocument
     */
    public function register(NewDocumentFile $file): Document
    {
        $actor = $file->actor;
        DocumentAccess::assertCanManageDepartment($actor, $file->departmentId);

        $format = DocumentFormat::fromMimeType($file->detectedMimeType);
        $fileName = new FileName($file->originalFileName);
        $size = self::sizeOf($file->filePath);
        $departmentId = new OwningDepartmentId($file->departmentId);
        $contentHash = self::hashOf($file->filePath);

        $existing = $this->documents->activeIdWithHash($departmentId, $contentHash);
        if (null !== $existing) {
            throw DuplicateDocument::of($existing, $contentHash);
        }

        $id = new DocumentId($file->documentId);
        $key = StorageKey::forOriginal($departmentId, $id, $format);
        $now = $this->clock->now();
        $uploader = new UploaderId($actor->userId);
        $document = DocumentSource::Upload === $file->source
            ? Document::upload($id, $departmentId, $uploader, $fileName, $format, $size, $contentHash, $key, $now)
            : Document::import($id, $departmentId, $file->source, (string) $file->externalId, $uploader, $fileName, $format, $size, $contentHash, $key, $now);

        $this->storage->store($key, $file->filePath);
        try {
            $this->documents->save($document);
        } catch (\Throwable $e) {
            // Otro registro igual ganó la carrera (DuplicateDocument) u otro
            // error: el archivo copiado no pertenece a ningún documento.
            $this->storage->deleteDocument($departmentId, $id);

            throw $e;
        }

        $this->events->publish(new DocumentUploaded(
            $actor,
            $id->value,
            $departmentId->value,
            $fileName->value,
            $format->value,
            $document->source()->value,
            $size,
            $contentHash->value,
            $now,
        ));
        $this->queue->enqueue(new ProcessDocument($id->value, $actor->userId, $document->generation()));

        return $document;
    }

    /**
     * Antes de calcular el hash: no se lee entero un archivo que se va a
     * rechazar.
     */
    private static function sizeOf(string $filePath): int
    {
        clearstatcache(true, $filePath);
        $size = is_file($filePath) ? filesize($filePath) : false;
        if (false === $size) {
            throw new \RuntimeException(\sprintf('No se puede leer el archivo %s.', $filePath));
        }
        if ($size > Document::MAX_SIZE_BYTES) {
            throw InvalidDocumentSize::tooLarge($size, Document::MAX_SIZE_BYTES);
        }

        return $size;
    }

    private static function hashOf(string $filePath): ContentHash
    {
        // hash_file() lee el archivo por bloques, sin cargarlo en memoria.
        $hash = hash_file('sha256', $filePath);
        if (false === $hash) {
            throw new \RuntimeException(\sprintf('No se puede leer el archivo %s.', $filePath));
        }

        return new ContentHash($hash);
    }
}
