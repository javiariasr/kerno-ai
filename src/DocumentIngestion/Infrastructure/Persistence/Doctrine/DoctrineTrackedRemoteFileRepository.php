<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFile;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileId;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTrackedRemoteFileRepository implements TrackedRemoteFileRepository
{
    private SavepointFlusher $flusher;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
        $this->flusher = new SavepointFlusher($entityManager);
    }

    public function save(TrackedRemoteFile $file): void
    {
        $this->flusher->save($file);
    }

    public function remove(TrackedRemoteFile $file): void
    {
        $this->entityManager->remove($file);
        $this->entityManager->flush();
    }

    public function ofId(TrackedRemoteFileId $id): ?TrackedRemoteFile
    {
        return $this->entityManager->find(TrackedRemoteFile::class, $id);
    }

    public function ofMappingAndExternalId(FolderMappingId $mappingId, RemoteId $externalId): ?TrackedRemoteFile
    {
        return $this->entityManager->getRepository(TrackedRemoteFile::class)->findOneBy([
            'mappingId' => $mappingId,
            'externalId' => $externalId,
        ]);
    }

    public function ofMapping(FolderMappingId $mappingId): array
    {
        /** @var list<TrackedRemoteFile> $files */
        $files = $this->entityManager->getRepository(TrackedRemoteFile::class)->findBy(
            ['mappingId' => $mappingId],
            ['firstSeenAt' => 'ASC', 'id' => 'ASC'],
        );

        return $files;
    }

    public function ofDocument(DocumentId $documentId): ?TrackedRemoteFile
    {
        return $this->entityManager->getRepository(TrackedRemoteFile::class)->findOneBy(['documentId' => $documentId]);
    }
}
