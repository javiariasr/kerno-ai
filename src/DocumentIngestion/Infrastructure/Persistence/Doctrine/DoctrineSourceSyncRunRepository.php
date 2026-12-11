<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine;

use App\DocumentIngestion\Domain\Source\Exception\SyncAlreadyInProgress;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\SourceSyncRun;
use App\DocumentIngestion\Domain\Source\SourceSyncRunRepository;
use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineSourceSyncRunRepository implements SourceSyncRunRepository
{
    private SavepointFlusher $flusher;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
        $this->flusher = new SavepointFlusher($entityManager);
    }

    public function save(SourceSyncRun $run): void
    {
        $this->flusher->save($run, [
            'uniq_source_sync_runs_active' => static fn () => SyncAlreadyInProgress::forMapping($run->mappingId()),
        ]);
    }

    public function ofId(SyncRunId $id): ?SourceSyncRun
    {
        return $this->entityManager->find(SourceSyncRun::class, $id);
    }

    public function activeOf(FolderMappingId $mappingId): ?SourceSyncRun
    {
        /** @var SourceSyncRun|null $run */
        $run = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(SourceSyncRun::class, 'r')
            ->where('r.mappingId = :mapping')
            ->andWhere('r.status IN (:active)')
            ->setParameter('mapping', $mappingId->value)
            ->setParameter('active', [SyncRunStatus::Queued->value, SyncRunStatus::Running->value])
            ->getQuery()
            ->getOneOrNullResult();

        return $run;
    }
}
