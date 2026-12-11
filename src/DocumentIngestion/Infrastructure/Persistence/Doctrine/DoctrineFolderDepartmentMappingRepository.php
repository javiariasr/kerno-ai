<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine;

use App\DocumentIngestion\Domain\Source\Exception\FolderAlreadyLinked;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMappingRepository;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\MappingStatus;
use App\DocumentIngestion\Domain\Source\SourceSyncRun;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFile;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineFolderDepartmentMappingRepository implements FolderDepartmentMappingRepository
{
    private SavepointFlusher $flusher;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
        $this->flusher = new SavepointFlusher($entityManager);
    }

    public function save(FolderDepartmentMapping $mapping): void
    {
        $this->flusher->save($mapping, [
            'uniq_folder_mappings_department_folder' => static fn () => FolderAlreadyLinked::to($mapping->remoteFolderId(), $mapping->departmentId()),
        ]);
    }

    public function ofId(FolderMappingId $id): ?FolderDepartmentMapping
    {
        return $this->entityManager->find(FolderDepartmentMapping::class, $id);
    }

    /**
     * La base de datos borra en cascada los archivos rastreados y las
     * ejecuciones. Los que estén cargados en memoria se separan del
     * EntityManager: un flush posterior intentaría actualizar filas que ya no
     * existen.
     */
    public function remove(FolderDepartmentMapping $mapping): void
    {
        $identityMap = $this->entityManager->getUnitOfWork()->getIdentityMap();
        foreach ([TrackedRemoteFile::class, SourceSyncRun::class] as $class) {
            foreach ($identityMap[$class] ?? [] as $entity) {
                if (($entity instanceof TrackedRemoteFile || $entity instanceof SourceSyncRun) && $entity->mappingId()->equals($mapping->id())) {
                    $this->entityManager->detach($entity);
                }
            }
        }

        $this->entityManager->remove($mapping);
        $this->entityManager->flush();
    }

    public function activeIds(): array
    {
        $ids = $this->entityManager->createQueryBuilder()
            ->select('m.id')
            ->from(FolderDepartmentMapping::class, 'm')
            ->where('m.status = :active')
            ->orderBy('m.createdAt')
            ->addOrderBy('m.id')
            ->setParameter('active', MappingStatus::Active->value)
            ->getQuery()
            ->getSingleColumnResult();

        // Según la versión del ORM, una columna escalar llega ya convertida
        // por su tipo o como texto.
        return array_values(array_map(
            static fn (mixed $id): FolderMappingId => $id instanceof FolderMappingId ? $id : new FolderMappingId(\is_string($id) ? $id : ''),
            $ids,
        ));
    }

    public function notSuspendedOwnedBy(SourceUserId $ownerId): array
    {
        /** @var list<FolderDepartmentMapping> $mappings */
        $mappings = $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(FolderDepartmentMapping::class, 'm')
            ->where('m.ownerId = :owner')
            ->andWhere('m.status <> :suspended')
            ->orderBy('m.createdAt')
            ->setParameter('owner', $ownerId->value)
            ->setParameter('suspended', MappingStatus::Suspended->value)
            ->getQuery()
            ->getResult();

        return $mappings;
    }
}
