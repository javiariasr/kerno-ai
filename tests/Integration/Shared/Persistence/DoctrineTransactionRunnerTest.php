<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Persistence;

use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\Shared\Infrastructure\Persistence\Doctrine\DoctrineTransactionRunner;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * DAMA abre una transacción por test, así que la del runner es aquí un
 * savepoint: se comprueba que se confirma o se deshace solo su parte.
 */
final class DoctrineTransactionRunnerTest extends KernelTestCase
{
    private const string DEPARTMENT_ID = '0193b3a0-0000-7000-8000-000000000001';

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private DoctrineTransactionRunner $runner;

    protected function setUp(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->runner = new DoctrineTransactionRunner($entityManager);
    }

    public function testFlushesPendingEntitiesAndReturnsTheResult(): void
    {
        $result = $this->runner->run(function (): string {
            $this->entityManager->persist(Department::create(
                new DepartmentId(self::DEPARTMENT_ID),
                new DepartmentCode('TX_OK'),
                'Transacción confirmada',
                new \DateTimeImmutable('2026-12-11 10:00:00+00:00'),
            ));

            return 'hecho';
        });

        self::assertSame('hecho', $result);
        self::assertSame(1, $this->departmentRows());
    }

    public function testRollsBackAndRethrowsTheOriginalException(): void
    {
        $failure = new \DomainException('fallo de dominio');
        $caught = null;

        try {
            $this->runner->run(function () use ($failure): never {
                $this->connection->insert('departments', [
                    'id' => self::DEPARTMENT_ID,
                    'code' => 'TX_KO',
                    'name' => 'Transacción deshecha',
                    'active' => 'true',
                    'created_at' => '2026-12-11 10:00:00+00',
                    'updated_at' => '2026-12-11 10:00:00+00',
                ]);

                throw $failure;
            });
        } catch (\DomainException $e) {
            $caught = $e;
        }

        self::assertSame($failure, $caught);
        self::assertSame(0, $this->departmentRows());
        // Al contrario que wrapInTransaction(), no cierra el EntityManager:
        // el worker lo necesita para registrar el fallo después.
        self::assertTrue($this->entityManager->isOpen());
    }

    public function testInnerFailureDoesNotUndoTheOuterTransaction(): void
    {
        $this->runner->run(function (): void {
            $this->entityManager->persist(Department::create(
                new DepartmentId(self::DEPARTMENT_ID),
                new DepartmentCode('TX_OUT'),
                'Transacción exterior',
                new \DateTimeImmutable('2026-12-11 10:00:00+00:00'),
            ));
            $this->entityManager->flush();

            try {
                $this->runner->run(static function (): never {
                    throw new \RuntimeException('fallo interior');
                });
            } catch (\RuntimeException) {
            }
        });

        self::assertSame(1, $this->departmentRows());
    }

    private function departmentRows(): int
    {
        $count = $this->connection->fetchOne('SELECT count(*) FROM departments WHERE id = ?', [self::DEPARTMENT_ID]);
        \assert(\is_int($count));

        return $count;
    }
}
