<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\Department\Exception\DepartmentInactive;
use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\Exception\InvalidFullName;
use App\IdentityAccess\Domain\User\HashedPassword;
use App\IdentityAccess\Domain\User\Role;
use App\IdentityAccess\Domain\User\User;
use App\IdentityAccess\Domain\User\UserId;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    private const string USER_ID = '019b0a3c-0000-7000-8000-000000000001';

    private \DateTimeImmutable $t0;
    private Department $direccion;
    private Department $comercial;
    private Department $taller;

    protected function setUp(): void
    {
        $this->t0 = new \DateTimeImmutable('2026-12-10 09:00:00');
        $this->direccion = self::department('019b0a3c-0000-7000-8000-0000000000d1', 'DIR');
        $this->comercial = self::department('019b0a3c-0000-7000-8000-0000000000d2', 'COM');
        $this->taller = self::department('019b0a3c-0000-7000-8000-0000000000d3', 'TALLER');
    }

    public function testRegister(): void
    {
        $user = $this->user([$this->direccion, $this->comercial]);

        self::assertTrue($user->id()->equals(new UserId(self::USER_ID)));
        self::assertSame('ana@empresa.es', $user->email()->value);
        self::assertSame('Ana García', $user->fullName());
        self::assertSame(Role::User, $user->role());
        self::assertSame('hash', $user->passwordHash()->value);
        self::assertTrue($user->isActive());
        self::assertSame($this->t0, $user->createdAt());
        self::assertSame($this->t0, $user->updatedAt());
        self::assertSame(['DIR', 'COM'], $this->codesOf($user));
    }

    public function testRegisterWithoutDepartments(): void
    {
        self::assertSame([], $this->user([])->departmentIds());
    }

    public function testRegisterRejectsBlankName(): void
    {
        $this->expectException(InvalidFullName::class);

        User::register(new UserId(self::USER_ID), new Email('ana@empresa.es'), ' ', Role::User, new HashedPassword('hash'), [], $this->t0);
    }

    public function testRegisterRejectsInactiveDepartment(): void
    {
        $this->taller->deactivate($this->t0);

        $this->expectException(DepartmentInactive::class);

        $this->user([$this->direccion, $this->taller]);
    }

    public function testReassignDeduplicatesDepartments(): void
    {
        $user = $this->user([]);
        // Otra instancia con el mismo id cuenta como el mismo departamento.
        $comercialCopy = self::department($this->comercial->id()->value, 'COM');

        $user->reassignDepartments([$this->comercial, $this->direccion, $this->comercial, $comercialCopy], $this->t1());

        self::assertSame(['COM', 'DIR'], $this->codesOf($user));
        self::assertCount(2, $user->memberships());
    }

    public function testReassignAddsRemovesAndKeepsAssignmentDate(): void
    {
        $user = $this->user([$this->direccion, $this->comercial]);

        $user->reassignDepartments([$this->comercial, $this->taller], $this->t1());

        self::assertSame(['COM', 'TALLER'], $this->codesOf($user));
        $assignedAt = [];
        foreach ($user->memberships() as $membership) {
            $assignedAt[$membership->department()->code()->value] = $membership->assignedAt();
            self::assertSame($user, $membership->user());
        }
        self::assertSame($this->t0, $assignedAt['COM'], 'La pertenencia que se mantiene conserva su fecha.');
        self::assertEquals($this->t1(), $assignedAt['TALLER']);
        self::assertEquals($this->t1(), $user->updatedAt());
    }

    public function testReassignRejectsInactiveDepartmentWithoutPartialChanges(): void
    {
        $user = $this->user([$this->direccion]);
        $this->taller->deactivate($this->t0);

        try {
            $user->reassignDepartments([$this->comercial, $this->taller], $this->t1());
            self::fail('Se esperaba DepartmentInactive.');
        } catch (DepartmentInactive $e) {
            self::assertStringContainsString('TALLER', $e->getMessage());
        }

        self::assertSame(['DIR'], $this->codesOf($user));
        self::assertSame($this->t0, $user->updatedAt());
    }

    public function testReassignToEmptyRemovesAllDepartments(): void
    {
        $user = $this->user([$this->direccion, $this->comercial]);

        $user->reassignDepartments([], $this->t1());

        self::assertSame([], $user->departmentIds());
    }

    public function testReassignWithSameSetDoesNotTouchUpdatedAt(): void
    {
        $user = $this->user([$this->direccion, $this->comercial]);

        $user->reassignDepartments([$this->comercial, $this->direccion], $this->t1());

        self::assertSame($this->t0, $user->updatedAt());
    }

    public function testReassignWorksOnDoctrineCollection(): void
    {
        // Al cargar desde base de datos la propiedad es una colección de
        // Doctrine, no un array: el agregado debe funcionar igual.
        $user = $this->user([$this->direccion, $this->comercial]);
        $property = new \ReflectionProperty(User::class, 'memberships');
        $collection = new ArrayCollection($user->memberships());
        $property->setValue($user, $collection);

        $user->reassignDepartments([$this->comercial, $this->taller], $this->t1());

        self::assertSame($collection, $property->getValue($user), 'Se modifica la colección, no se sustituye.');
        self::assertSame(['COM', 'TALLER'], $this->codesOf($user));
        self::assertCount(2, $collection);
    }

    public function testBelongsTo(): void
    {
        $user = $this->user([$this->direccion]);

        self::assertTrue($user->belongsTo(new DepartmentId($this->direccion->id()->value)));
        self::assertFalse($user->belongsTo($this->taller->id()));
    }

    public function testDepartmentIdsIncludeDepartmentsDeactivatedAfterAssignment(): void
    {
        $user = $this->user([$this->direccion, $this->comercial]);

        $this->comercial->deactivate($this->t1());

        self::assertSame(['DIR', 'COM'], $this->codesOf($user));
    }

    public function testChangeRole(): void
    {
        $user = $this->user([]);

        $user->changeRole(Role::User, $this->t1());
        self::assertSame($this->t0, $user->updatedAt(), 'Mismo rol: sin cambios.');

        $user->changeRole(Role::Admin, $this->t1());
        self::assertSame(Role::Admin, $user->role());
        self::assertEquals($this->t1(), $user->updatedAt());
    }

    public function testRename(): void
    {
        $user = $this->user([]);

        $user->rename('  Ana García López ', $this->t1());

        self::assertSame('Ana García López', $user->fullName());
        self::assertEquals($this->t1(), $user->updatedAt());
    }

    public function testRenameRejectsNameLongerThan150Characters(): void
    {
        $this->expectException(InvalidFullName::class);

        $this->user([])->rename(str_repeat('a', 151), $this->t1());
    }

    public function testChangePassword(): void
    {
        $user = $this->user([]);

        $user->changePassword(new HashedPassword('nuevo-hash'), $this->t1());

        self::assertSame('nuevo-hash', $user->passwordHash()->value);
        self::assertEquals($this->t1(), $user->updatedAt());
    }

    public function testDeactivateAndReactivate(): void
    {
        $user = $this->user([]);
        $t2 = new \DateTimeImmutable('2026-12-12');

        $user->deactivate($this->t1());
        $user->deactivate($t2);
        self::assertFalse($user->isActive());
        self::assertEquals($this->t1(), $user->updatedAt(), 'Desactivar dos veces no cambia nada.');

        $user->reactivate($t2);
        self::assertTrue($user->isActive());
        self::assertSame($t2, $user->updatedAt());
    }

    /**
     * @param list<Department> $departments
     */
    private function user(array $departments): User
    {
        return User::register(
            new UserId(self::USER_ID),
            new Email('Ana@Empresa.es'),
            ' Ana García ',
            Role::User,
            new HashedPassword('hash'),
            $departments,
            $this->t0,
        );
    }

    private function t1(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-11 10:00:00');
    }

    /**
     * @return list<string>
     */
    private function codesOf(User $user): array
    {
        $byId = [];
        foreach ([$this->direccion, $this->comercial, $this->taller] as $department) {
            $byId[$department->id()->value] = $department->code()->value;
        }

        return array_map(static fn (DepartmentId $id): string => $byId[$id->value], $user->departmentIds());
    }

    private static function department(string $id, string $code): Department
    {
        return Department::create(new DepartmentId($id), new DepartmentCode($code), $code, new \DateTimeImmutable('2026-12-01'));
    }
}
