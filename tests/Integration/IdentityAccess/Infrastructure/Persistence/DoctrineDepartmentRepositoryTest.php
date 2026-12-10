<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Infrastructure\Persistence;

use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Infrastructure\Persistence\Doctrine\DoctrineDepartmentRepository;
use App\Tests\Integration\IdentityAccess\IdentityAccessKernelTestCase;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class DoctrineDepartmentRepositoryTest extends IdentityAccessKernelTestCase
{
    private const string DIR = '019b0a3c-0000-7000-8000-0000000000d1';
    private const string COM = '019b0a3c-0000-7000-8000-0000000000d2';
    private const string TALLER = '019b0a3c-0000-7000-8000-0000000000d3';

    private DoctrineDepartmentRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new DoctrineDepartmentRepository($this->entityManager);
    }

    public function testSavesAndReloadsEveryField(): void
    {
        $department = self::department(self::COM, 'COM', 'Comercial');
        $department->deactivate(self::t1());
        $this->repository->save($department);
        $this->flushAndClear();

        $reloaded = $this->repository->ofId(new DepartmentId(self::COM));

        self::assertNotNull($reloaded);
        self::assertNotSame($department, $reloaded);
        self::assertInstanceOf(DepartmentId::class, $reloaded->id());
        self::assertSame(self::COM, $reloaded->id()->value);
        self::assertInstanceOf(DepartmentCode::class, $reloaded->code());
        self::assertSame('COM', $reloaded->code()->value);
        self::assertSame('Comercial', $reloaded->name());
        self::assertFalse($reloaded->isActive());
        self::assertEquals(self::t0(), $reloaded->createdAt());
        self::assertEquals(self::t1(), $reloaded->updatedAt());
    }

    public function testRenamePersists(): void
    {
        $this->repository->save(self::department(self::COM, 'COM', 'Comercial'));
        $this->flushAndClear();

        $department = $this->repository->ofId(new DepartmentId(self::COM));
        self::assertNotNull($department);
        $department->rename('Ventas', self::t1());
        $this->flushAndClear();

        self::assertSame('Ventas', $this->repository->ofId(new DepartmentId(self::COM))?->name());
    }

    public function testOfIdReturnsNullForUnknownId(): void
    {
        self::assertNull($this->repository->ofId(new DepartmentId(self::DIR)));
    }

    public function testOfCode(): void
    {
        $this->repository->save(self::department(self::TALLER, 'TALLER', 'Taller'));
        $this->flushAndClear();

        self::assertSame(self::TALLER, $this->repository->ofCode(new DepartmentCode('TALLER'))?->id()->value);
        self::assertNull($this->repository->ofCode(new DepartmentCode('NO_EXISTE')));
    }

    public function testOfIdsReturnsOnlyExistingDepartmentsOrderedByCode(): void
    {
        $this->repository->save(self::department(self::TALLER, 'TALLER', 'Taller'));
        $this->repository->save(self::department(self::COM, 'COM', 'Comercial'));
        $this->flushAndClear();

        $found = $this->repository->ofIds([
            new DepartmentId(self::TALLER),
            new DepartmentId(self::DIR),
            new DepartmentId(self::COM),
        ]);

        self::assertSame(['COM', 'TALLER'], array_map(static fn ($d): string => $d->code()->value, $found));
        self::assertSame([], $this->repository->ofIds([]));
    }

    public function testCodeIsUniqueInDatabase(): void
    {
        $this->repository->save(self::department(self::COM, 'COM', 'Comercial'));
        $this->repository->save(self::department(self::DIR, 'COM', 'Otro comercial'));

        $this->expectException(UniqueConstraintViolationException::class);

        $this->entityManager->flush();
    }

    public function testDepartmentWithMembersCannotBeDeleted(): void
    {
        $department = self::department(self::COM, 'COM', 'Comercial');
        $this->repository->save($department);
        $this->entityManager->persist(self::user('019b0a3c-0000-7000-8000-0000000000a1', 'ana@empresa.es', [$department]));
        $this->flushAndClear();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->connection->executeStatement('DELETE FROM departments WHERE id = ?', [self::COM]);
    }
}
