<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Persistence\Doctrine;

use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\Department\DepartmentRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * save() solo registra el agregado: el flush lo hace el middleware
 * doctrine_transaction del command.bus al terminar el caso de uso.
 */
final readonly class DoctrineDepartmentRepository implements DepartmentRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(Department $department): void
    {
        $this->entityManager->persist($department);
    }

    public function ofId(DepartmentId $id): ?Department
    {
        return $this->entityManager->find(Department::class, $id);
    }

    public function ofCode(DepartmentCode $code): ?Department
    {
        return $this->entityManager->getRepository(Department::class)->findOneBy(['code' => $code]);
    }

    public function ofIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<Department> $departments */
        $departments = $this->entityManager->createQueryBuilder()
            ->select('d')
            ->from(Department::class, 'd')
            ->where('d.id IN (:ids)')
            ->setParameter('ids', array_map(static fn (DepartmentId $id): string => $id->value, $ids))
            ->orderBy('d.code', 'ASC')
            ->getQuery()
            ->getResult();

        return $departments;
    }
}
