<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Infrastructure\Persistence;

use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\HashedPassword;
use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Domain\User\User;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Infrastructure\Persistence\Doctrine\DoctrineDepartmentRepository;
use App\IdentityAccess\Infrastructure\Persistence\Doctrine\DoctrineUserRepository;
use App\Tests\Integration\IdentityAccess\IdentityAccessKernelTestCase;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\PersistentCollection;

final class DoctrineUserRepositoryTest extends IdentityAccessKernelTestCase
{
    private const string ANA = '019b0a3c-0000-7000-8000-0000000000a1';
    private const string LUIS = '019b0a3c-0000-7000-8000-0000000000a2';
    private const string DIR = '019b0a3c-0000-7000-8000-0000000000d1';
    private const string COM = '019b0a3c-0000-7000-8000-0000000000d2';
    private const string TALLER = '019b0a3c-0000-7000-8000-0000000000d3';

    private DoctrineUserRepository $users;
    private DoctrineDepartmentRepository $departments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new DoctrineUserRepository($this->entityManager);
        $this->departments = new DoctrineDepartmentRepository($this->entityManager);

        $this->departments->save(self::department(self::DIR, 'DIR', 'Dirección'));
        $this->departments->save(self::department(self::COM, 'COM', 'Comercial'));
        $this->departments->save(self::department(self::TALLER, 'TALLER', 'Taller'));
        $this->flushAndClear();
    }

    public function testSavesAndReloadsUserWithMemberships(): void
    {
        $this->users->save(self::user(self::ANA, 'Ana@Empresa.es', $this->load(self::DIR, self::COM), Role::Manager));
        $this->flushAndClear();

        $user = $this->users->ofId(new UserId(self::ANA));

        self::assertNotNull($user);
        self::assertSame('ana@empresa.es', $user->email()->value);
        self::assertSame('Usuario de prueba', $user->fullName());
        self::assertSame(Role::Manager, $user->role());
        self::assertSame('$argon2id$v=19$m=65536,t=4,p=1$c2FsdA$aGFzaA', $user->passwordHash()->value);
        self::assertTrue($user->isActive());
        self::assertEquals(self::t0(), $user->createdAt());
        self::assertSame([self::DIR, self::COM], $this->sortedDepartmentIds($user));
        self::assertInstanceOf(PersistentCollection::class, $this->rawMemberships($user));
        self::assertSame([[self::ANA, self::DIR], [self::ANA, self::COM]], $this->membershipRows());
    }

    public function testOfEmailFindsUserRegardlessOfCase(): void
    {
        $this->users->save(self::user(self::ANA, 'ana@empresa.es', []));
        $this->flushAndClear();

        self::assertSame(self::ANA, $this->users->ofEmail(new Email('ANA@EMPRESA.ES'))?->id()->value);
        self::assertNull($this->users->ofEmail(new Email('nadie@empresa.es')));
        self::assertNull($this->users->ofId(new UserId(self::LUIS)));
    }

    public function testReassignDepartmentsOnPersistentCollection(): void
    {
        $this->users->save(self::user(self::ANA, 'ana@empresa.es', $this->load(self::DIR, self::COM)));
        $this->flushAndClear();

        $user = $this->users->ofId(new UserId(self::ANA));
        self::assertNotNull($user);
        $collection = $this->rawMemberships($user);
        self::assertInstanceOf(PersistentCollection::class, $collection);

        $user->reassignDepartments($this->load(self::COM, self::TALLER, self::COM), self::t1());
        self::assertSame($collection, $this->rawMemberships($user), 'El dominio modifica la colección de Doctrine en lugar de sustituirla.');
        $this->flushAndClear();

        self::assertSame([[self::ANA, self::COM], [self::ANA, self::TALLER]], $this->membershipRows());
        $assignedAt = $this->connection->fetchAllKeyValue('SELECT department_id, assigned_at FROM user_departments WHERE user_id = ?', [self::ANA]);
        self::assertEquals(self::t0(), new \DateTimeImmutable((string) $assignedAt[self::COM]), 'COM se mantiene con su fecha original.');
        self::assertEquals(self::t1(), new \DateTimeImmutable((string) $assignedAt[self::TALLER]));
        self::assertEquals(self::t1(), $this->users->ofId(new UserId(self::ANA))?->updatedAt());
    }

    public function testReassignToEmptyDeletesAllMembershipRows(): void
    {
        $this->users->save(self::user(self::ANA, 'ana@empresa.es', $this->load(self::DIR, self::COM)));
        $this->flushAndClear();

        $user = $this->users->ofId(new UserId(self::ANA));
        self::assertNotNull($user);
        $user->reassignDepartments([], self::t1());
        $this->flushAndClear();

        self::assertSame([], $this->membershipRows());
        self::assertSame([], $this->users->ofId(new UserId(self::ANA))?->departmentIds());
    }

    public function testOtherFieldChangesPersist(): void
    {
        $this->users->save(self::user(self::ANA, 'ana@empresa.es', []));
        $this->flushAndClear();

        $user = $this->users->ofId(new UserId(self::ANA));
        self::assertNotNull($user);
        $user->rename('Ana García', self::t1());
        $user->changeRole(Role::Admin, self::t1());
        $user->changePassword(new HashedPassword('nuevo-hash'), self::t1());
        $user->deactivate(self::t1());
        $this->flushAndClear();

        $reloaded = $this->users->ofId(new UserId(self::ANA));
        self::assertNotNull($reloaded);
        self::assertSame('Ana García', $reloaded->fullName());
        self::assertSame(Role::Admin, $reloaded->role());
        self::assertSame('nuevo-hash', $reloaded->passwordHash()->value);
        self::assertFalse($reloaded->isActive());
    }

    public function testEmailIsUniqueInDatabase(): void
    {
        $this->users->save(self::user(self::ANA, 'ana@empresa.es', []));
        $this->users->save(self::user(self::LUIS, 'ANA@empresa.es', []));

        $this->expectException(UniqueConstraintViolationException::class);

        $this->entityManager->flush();
    }

    public function testDatabaseRejectsUnknownRole(): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('users_role_check');

        $this->connection->executeStatement(
            "INSERT INTO users (id, email, full_name, role, password_hash, active, created_at, updated_at)
             VALUES (?, 'x@empresa.es', 'X', 'ROLE_ROOT', 'h', true, now(), now())",
            [self::LUIS],
        );
    }

    public function testDeletingUserDeletesItsMemberships(): void
    {
        $this->users->save(self::user(self::ANA, 'ana@empresa.es', $this->load(self::DIR)));
        $this->flushAndClear();

        $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [self::ANA]);

        self::assertSame([], $this->membershipRows());
    }

    /**
     * @return list<Department>
     */
    private function load(string ...$ids): array
    {
        $byId = [];
        foreach ($this->departments->ofIds(array_map(static fn (string $id): DepartmentId => new DepartmentId($id), array_values(array_unique($ids)))) as $department) {
            $byId[$department->id()->value] = $department;
        }

        return array_map(static fn (string $id): Department => $byId[$id], array_values($ids));
    }

    /**
     * @return list<string>
     */
    private function sortedDepartmentIds(User $user): array
    {
        $ids = array_map(static fn (DepartmentId $id): string => $id->value, $user->departmentIds());
        sort($ids);

        return $ids;
    }

    /**
     * @return list<array{string, string}>
     */
    private function membershipRows(): array
    {
        /** @var list<array{string, string}> $rows */
        $rows = $this->connection->fetchAllNumeric('SELECT user_id, department_id FROM user_departments ORDER BY user_id, department_id');

        return $rows;
    }

    private function rawMemberships(User $user): mixed
    {
        return (new \ReflectionProperty(User::class, 'memberships'))->getValue($user);
    }
}
