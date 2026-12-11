<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Document\Exception\DuplicateDocument;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Al contrario que los repositorios del Hito 1, save() hace flush: es la
 * única forma de detectar aquí la violación del índice único de
 * deduplicación (dos subidas simultáneas del mismo archivo) y traducirla a
 * DuplicateDocument. El flush va dentro de un savepoint para que, tras el
 * error, la transacción del caso de uso siga siendo utilizable y se pueda
 * consultar el documento existente.
 */
final readonly class DoctrineDocumentRepository implements DocumentRepository
{
    private const string DEDUPLICATION_INDEX = 'uniq_documents_department_hash_active';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(Document $document): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->entityManager->persist($document);
            $this->entityManager->flush();
            $connection->commit();
        } catch (UniqueConstraintViolationException $e) {
            $connection->rollBack();

            if (!str_contains($e->getMessage(), self::DEDUPLICATION_INDEX)) {
                throw $e;
            }

            throw DuplicateDocument::of($this->activeIdWithHash($document->departmentId(), $document->contentHash()) ?? $document->id(), $document->contentHash());
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    public function ofId(DocumentId $id): ?Document
    {
        return $this->entityManager->find(Document::class, $id);
    }

    public function activeIdWithHash(OwningDepartmentId $departmentId, ContentHash $hash): ?DocumentId
    {
        $id = $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM documents WHERE department_id = :department AND content_hash_sha256 = :hash AND status <> :deleted',
            ['department' => $departmentId->value, 'hash' => $hash->value, 'deleted' => DocumentStatus::Deleted->value],
        );

        return \is_string($id) ? new DocumentId($id) : null;
    }
}
