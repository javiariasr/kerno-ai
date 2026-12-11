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
use App\DocumentIngestion\Domain\Document\Exception\DuplicateDocument;
use App\DocumentIngestion\Domain\Document\Exception\InvalidDocumentSize;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Document\UploaderId;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Registra el documento como pending y pone en cola su procesamiento. Corre
 * dentro de la transacción de command.bus: el documento, el evento (y su
 * auditoría) y el mensaje en cola se confirman juntos.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class UploadDocumentHandler
{
    public function __construct(
        private DocumentRepository $documents,
        private DocumentStorage $storage,
        private DocumentProcessingQueue $queue,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(UploadDocument $command): void
    {
        $actor = $command->actor;
        DocumentAccess::assertCanManageDepartment($actor, $command->departmentId);

        $format = DocumentFormat::fromMimeType($command->detectedMimeType);
        $fileName = new FileName($command->originalFileName);

        // Antes de calcular el hash: no se lee entero un archivo que se va a rechazar.
        clearstatcache(true, $command->filePath);
        $size = is_file($command->filePath) ? filesize($command->filePath) : false;
        if (false === $size) {
            throw new \RuntimeException(\sprintf('No se puede leer el archivo subido %s.', $command->filePath));
        }
        if ($size > Document::MAX_SIZE_BYTES) {
            throw InvalidDocumentSize::tooLarge($size, Document::MAX_SIZE_BYTES);
        }

        $departmentId = new OwningDepartmentId($command->departmentId);
        // hash_file() lee el archivo por bloques, sin cargarlo en memoria.
        $hash = hash_file('sha256', $command->filePath);
        if (false === $hash) {
            throw new \RuntimeException(\sprintf('No se puede leer el archivo subido %s.', $command->filePath));
        }
        $contentHash = new ContentHash($hash);

        $existing = $this->documents->activeIdWithHash($departmentId, $contentHash);
        if (null !== $existing) {
            throw DuplicateDocument::of($existing, $contentHash);
        }

        $id = new DocumentId($command->documentId);
        $key = StorageKey::forOriginal($departmentId, $id, $format);
        $now = $this->clock->now();
        $document = Document::upload($id, $departmentId, new UploaderId($actor->userId), $fileName, $format, $size, $contentHash, $key, $now);

        $this->storage->store($key, $command->filePath);
        try {
            $this->documents->save($document);
        } catch (\Throwable $e) {
            // Otra subida igual ganó la carrera (DuplicateDocument) u otro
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
    }
}
