<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess;

use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\HashedPassword;
use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Domain\User\User;
use App\IdentityAccess\Domain\User\UserId;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Base de los tests contra PostgreSQL. DAMA envuelve cada test en una
 * transacción que se deshace al terminar.
 */
abstract class IdentityAccessKernelTestCase extends KernelTestCase
{
    protected EntityManagerInterface $entityManager;
    protected Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
    }

    /**
     * Escribe en la base de datos y vacía el identity map, para que la
     * siguiente lectura hidrate desde PostgreSQL y no desde memoria.
     */
    protected function flushAndClear(): void
    {
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    protected static function department(string $id, string $code, string $name, ?\DateTimeImmutable $now = null): Department
    {
        return Department::create(new DepartmentId($id), new DepartmentCode($code), $name, $now ?? self::t0());
    }

    /**
     * @param list<Department> $departments
     */
    protected static function user(string $id, string $email, array $departments, Role $role = Role::User): User
    {
        return User::register(
            new UserId($id),
            new Email($email),
            'Usuario de prueba',
            $role,
            new HashedPassword('$argon2id$v=19$m=65536,t=4,p=1$c2FsdA$aGFzaA'),
            $departments,
            self::t0(),
        );
    }

    protected static function t0(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('UTC'));
    }

    protected static function t1(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-11 10:30:00', new \DateTimeZone('UTC'));
    }
}
