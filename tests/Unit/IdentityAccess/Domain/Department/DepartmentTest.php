<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Domain\Department;

use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentCode;
use App\IdentityAccess\Domain\Department\DepartmentId;
use App\IdentityAccess\Domain\Department\Exception\InvalidDepartmentName;
use PHPUnit\Framework\TestCase;

final class DepartmentTest extends TestCase
{
    private const string ID = '019b0a3c-7d2e-7c41-9f3a-2b6d8e1f4a5c';

    public function testCreateStartsActiveWithTrimmedName(): void
    {
        $now = new \DateTimeImmutable('2026-12-10 09:00:00');

        $department = Department::create(new DepartmentId(self::ID), new DepartmentCode('COM'), '  Comercial ', $now);

        self::assertTrue($department->id()->equals(new DepartmentId(self::ID)));
        self::assertSame('COM', $department->code()->value);
        self::assertSame('Comercial', $department->name());
        self::assertTrue($department->isActive());
        self::assertSame($now, $department->createdAt());
        self::assertSame($now, $department->updatedAt());
    }

    public function testRejectsBlankName(): void
    {
        $this->expectException(InvalidDepartmentName::class);

        self::department(name: '   ');
    }

    public function testRejectsNameLongerThan120Characters(): void
    {
        $this->expectException(InvalidDepartmentName::class);

        self::department(name: str_repeat('ñ', 121));
    }

    public function testRenameChangesNameAndUpdatedAt(): void
    {
        $department = self::department();
        $later = new \DateTimeImmutable('2026-12-11 10:00:00');

        $department->rename(' Ventas ', $later);

        self::assertSame('Ventas', $department->name());
        self::assertSame($later, $department->updatedAt());
    }

    public function testRenameWithSameNameIsNoOp(): void
    {
        $department = self::department(name: 'Comercial');
        $before = $department->updatedAt();

        $department->rename('Comercial', new \DateTimeImmutable('2026-12-11'));

        self::assertSame($before, $department->updatedAt());
    }

    public function testRenameRejectsInvalidNameWithoutChanges(): void
    {
        $department = self::department(name: 'Comercial');

        try {
            $department->rename('', new \DateTimeImmutable('2026-12-11'));
            self::fail('Se esperaba InvalidDepartmentName.');
        } catch (InvalidDepartmentName) {
        }

        self::assertSame('Comercial', $department->name());
    }

    public function testDeactivateAndReactivate(): void
    {
        $department = self::department();
        $deactivatedAt = new \DateTimeImmutable('2026-12-11');
        $reactivatedAt = new \DateTimeImmutable('2026-12-12');

        $department->deactivate($deactivatedAt);
        self::assertFalse($department->isActive());
        self::assertSame($deactivatedAt, $department->updatedAt());

        $department->deactivate(new \DateTimeImmutable('2026-12-13'));
        self::assertSame($deactivatedAt, $department->updatedAt(), 'Desactivar dos veces no cambia nada.');

        $department->reactivate($reactivatedAt);
        self::assertTrue($department->isActive());
        self::assertSame($reactivatedAt, $department->updatedAt());

        $department->reactivate(new \DateTimeImmutable('2026-12-14'));
        self::assertSame($reactivatedAt, $department->updatedAt(), 'Reactivar dos veces no cambia nada.');
    }

    public function testCodeCannotChangeAfterCreation(): void
    {
        // Sin setter y con propiedad readonly: ni el dominio ni un adaptador
        // pueden reasignar el código una vez construido el agregado.
        self::assertTrue((new \ReflectionProperty(Department::class, 'code'))->isReadOnly());
        self::assertTrue((new \ReflectionClass(DepartmentCode::class))->isReadOnly());

        $setters = array_filter(
            (new \ReflectionClass(Department::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn (\ReflectionMethod $m): bool => str_contains(strtolower($m->getName()), 'code') && 'code' !== $m->getName(),
        );
        self::assertSame([], array_values($setters));
    }

    private static function department(string $name = 'Comercial'): Department
    {
        return Department::create(
            new DepartmentId(self::ID),
            new DepartmentCode('COM'),
            $name,
            new \DateTimeImmutable('2026-12-10 09:00:00'),
        );
    }
}
