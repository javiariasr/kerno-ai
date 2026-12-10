<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Application;

use App\IdentityAccess\Application\Department\Command\CreateDepartment;
use App\IdentityAccess\Application\Department\Command\DeactivateDepartment;
use App\IdentityAccess\Application\Department\Command\ReactivateDepartment;
use App\IdentityAccess\Application\Department\Command\UpdateDepartment;
use App\IdentityAccess\Application\Department\Query\GetDepartment;
use App\IdentityAccess\Application\Department\Query\ListDepartments;
use App\IdentityAccess\Application\Event\DepartmentCreated;
use App\IdentityAccess\Application\Event\DepartmentDeactivated;
use App\IdentityAccess\Application\Event\DepartmentReactivated;
use App\IdentityAccess\Application\Event\DepartmentUpdated;
use App\IdentityAccess\Domain\Department\Exception\DepartmentCodeAlreadyInUse;
use App\IdentityAccess\Domain\Department\Exception\DepartmentNotFound;
use App\IdentityAccess\Domain\Department\Exception\InvalidDepartmentCode;

final class DepartmentUseCasesTest extends ApplicationTestCase
{
    private const string DIR = '019b0a3c-0000-7000-8000-0000000000d1';
    private const string COM = '019b0a3c-0000-7000-8000-0000000000d2';
    private const string TALLER = '019b0a3c-0000-7000-8000-0000000000d3';

    public function testCreateDepartmentPersistsAndPublishesEvent(): void
    {
        $this->createDepartment(self::COM, 'COM', 'Comercial');

        $row = $this->connection->fetchAssociative('SELECT code, name, active FROM departments WHERE id = ?', [self::COM]);
        self::assertSame(['code' => 'COM', 'name' => 'Comercial', 'active' => true], $row);

        $event = $this->events->single(DepartmentCreated::class);
        self::assertSame(self::COM, $event->departmentId);
        self::assertSame('COM', $event->code);
        self::assertSame('Comercial', $event->name);
        self::assertSame(self::ADMIN_ID, $event->actor->userId);
        self::assertEquals(self::now(), $event->occurredAt);
    }

    public function testCreateRejectsDuplicatedCode(): void
    {
        $this->createDepartment(self::COM, 'COM', 'Comercial');
        $this->events->clear();

        try {
            $this->createDepartment(self::DIR, 'COM', 'Otro');
            self::fail('Se esperaba DepartmentCodeAlreadyInUse.');
        } catch (DepartmentCodeAlreadyInUse) {
        }

        self::assertSame([], $this->events->all());
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM departments'));
    }

    public function testCreateRejectsInvalidCode(): void
    {
        $this->expectException(InvalidDepartmentCode::class);

        $this->dispatch(new CreateDepartment(self::admin(), self::COM, 'comercial', 'Comercial'));
    }

    public function testUpdateChangesOnlyTheName(): void
    {
        $this->createDepartment(self::COM, 'COM', 'Comercial');
        $this->events->clear();

        $this->dispatch(new UpdateDepartment(self::admin(), self::COM, 'Ventas'));

        self::assertSame(['code' => 'COM', 'name' => 'Ventas'], $this->connection->fetchAssociative('SELECT code, name FROM departments WHERE id = ?', [self::COM]));
        $event = $this->events->single(DepartmentUpdated::class);
        self::assertSame(['Comercial', 'Ventas', 'COM'], [$event->previousName, $event->newName, $event->code]);
    }

    public function testUpdateWithSameNamePublishesNothing(): void
    {
        $this->createDepartment(self::COM, 'COM', 'Comercial');
        $this->events->clear();

        $this->dispatch(new UpdateDepartment(self::admin(), self::COM, ' Comercial '));

        self::assertSame([], $this->events->all());
    }

    public function testDeactivateAndReactivate(): void
    {
        $this->createDepartment(self::TALLER, 'TALLER', 'Taller');
        $this->events->clear();

        $this->dispatch(new DeactivateDepartment(self::admin(), self::TALLER));
        $this->dispatch(new DeactivateDepartment(self::admin(), self::TALLER));
        self::assertFalse($this->connection->fetchOne('SELECT active FROM departments WHERE id = ?', [self::TALLER]));
        self::assertCount(1, $this->events->ofType(DepartmentDeactivated::class), 'Desactivar dos veces publica un solo evento.');

        $this->dispatch(new ReactivateDepartment(self::admin(), self::TALLER));
        $this->dispatch(new ReactivateDepartment(self::admin(), self::TALLER));
        self::assertTrue($this->connection->fetchOne('SELECT active FROM departments WHERE id = ?', [self::TALLER]));
        self::assertSame('TALLER', $this->events->single(DepartmentReactivated::class)->code);
    }

    public function testCommandsOnUnknownDepartmentFail(): void
    {
        $this->expectException(DepartmentNotFound::class);

        $this->dispatch(new DeactivateDepartment(self::admin(), self::DIR));
    }

    public function testListAndGetDepartments(): void
    {
        $this->createDepartment(self::DIR, 'DIR', 'Dirección');
        $this->createDepartment(self::COM, 'COM', 'Comercial');
        $this->createDepartment(self::TALLER, 'TALLER', 'Taller');
        $this->registerUser('019b0a3c-0000-7000-8000-0000000000a1', 'ana@empresa.es', [self::COM, self::DIR]);
        $this->registerUser('019b0a3c-0000-7000-8000-0000000000a2', 'luis@empresa.es', [self::COM]);
        $this->dispatch(new DeactivateDepartment(self::admin(), self::TALLER));

        $all = $this->ask(new ListDepartments(self::admin()));
        self::assertSame(['Comercial', 'Dirección', 'Taller'], array_map(static fn ($d): string => $d->name, $all));
        self::assertSame([2, 1, 0], array_map(static fn ($d): int => $d->memberCount, $all));

        $active = $this->ask(new ListDepartments(self::admin(), includeInactive: false));
        self::assertSame(['COM', 'DIR'], array_map(static fn ($d): string => $d->code, $active));

        self::assertSame(['TALLER'], array_map(static fn ($d): string => $d->code, $this->ask(new ListDepartments(self::admin(), search: 'tall'))));
        self::assertSame([], $this->ask(new ListDepartments(self::admin(), search: '%')), 'Los comodines de LIKE se buscan literalmente.');

        $view = $this->ask(new GetDepartment(self::admin(), self::TALLER));
        self::assertSame('Taller', $view->name);
        self::assertFalse($view->active);
        self::assertEquals(self::now(), $view->createdAt);
    }

    public function testGetUnknownDepartmentFails(): void
    {
        $this->expectException(DepartmentNotFound::class);

        $this->ask(new GetDepartment(self::admin(), self::DIR));
    }
}
