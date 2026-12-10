<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Application;

use App\IdentityAccess\Application\Event\UserDeactivated;
use App\IdentityAccess\Application\Event\UserDepartmentsReassigned;
use App\IdentityAccess\Application\Event\UserPasswordReset;
use App\IdentityAccess\Application\Event\UserReactivated;
use App\IdentityAccess\Application\Event\UserRegistered;
use App\IdentityAccess\Application\Event\UserRoleChanged;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\IdentityAccess\Application\User\Command\ReactivateUser;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\IdentityAccess\Application\User\Command\ResetUserPassword;
use App\IdentityAccess\Application\User\Command\UpdateUserProfile;
use App\IdentityAccess\Application\User\Query\GetUser;
use App\IdentityAccess\Application\User\Query\ListUsers;
use App\IdentityAccess\Application\Department\Command\DeactivateDepartment;
use App\IdentityAccess\Domain\Department\Exception\DepartmentInactive;
use App\IdentityAccess\Domain\Department\Exception\DepartmentNotFound;
use App\IdentityAccess\Domain\User\Exception\EmailAlreadyInUse;
use App\IdentityAccess\Domain\User\Exception\InvalidRole;
use App\IdentityAccess\Domain\User\Exception\PasswordTooWeak;
use App\IdentityAccess\Domain\User\Exception\UserNotFound;

final class UserUseCasesTest extends ApplicationTestCase
{
    private const string ANA = '019b0a3c-0000-7000-8000-0000000000a1';
    private const string LUIS = '019b0a3c-0000-7000-8000-0000000000a2';
    private const string DIR = '019b0a3c-0000-7000-8000-0000000000d1';
    private const string COM = '019b0a3c-0000-7000-8000-0000000000d2';
    private const string TALLER = '019b0a3c-0000-7000-8000-0000000000d3';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createDepartment(self::DIR, 'DIR', 'Dirección');
        $this->createDepartment(self::COM, 'COM', 'Comercial');
        $this->createDepartment(self::TALLER, 'TALLER', 'Taller');
        $this->events->clear();
    }

    public function testRegisterUserHashesPasswordAndPublishesEvent(): void
    {
        $this->dispatch(new RegisterUser(self::admin(), self::ANA, 'Ana@Empresa.es', 'Ana García', 'ROLE_MANAGER', self::PASSWORD, [self::DIR, self::COM, self::DIR]));

        $row = $this->connection->fetchAssociative('SELECT email, full_name, role, password_hash, active FROM users WHERE id = ?', [self::ANA]);
        self::assertIsArray($row);
        self::assertSame('ana@empresa.es', $row['email']);
        self::assertSame('ROLE_MANAGER', $row['role']);
        self::assertTrue($row['active']);
        self::assertIsString($row['password_hash']);
        self::assertNotSame(self::PASSWORD, $row['password_hash']);
        self::assertTrue(password_verify(self::PASSWORD, $row['password_hash']));

        $event = $this->events->single(UserRegistered::class);
        self::assertSame([self::ANA, 'ana@empresa.es', 'Ana García', 'ROLE_MANAGER'], [$event->userId, $event->email, $event->fullName, $event->role]);
        self::assertSame([self::DIR, self::COM], $event->departmentIds);
        self::assertSame(self::ADMIN_ID, $event->actor?->userId);
    }

    public function testRegisterRejectsDuplicatedEmail(): void
    {
        $this->registerUser(self::ANA, 'ana@empresa.es', []);

        $this->expectException(EmailAlreadyInUse::class);

        $this->registerUser(self::LUIS, 'ANA@empresa.es', []);
    }

    public function testRegisterRejectsWeakPasswordUnknownRoleAndDepartments(): void
    {
        foreach ([
            PasswordTooWeak::class => new RegisterUser(self::admin(), self::ANA, 'ana@empresa.es', 'Ana', 'ROLE_USER', 'corta', []),
            InvalidRole::class => new RegisterUser(self::admin(), self::ANA, 'ana@empresa.es', 'Ana', 'ROLE_ROOT', self::PASSWORD, []),
            DepartmentNotFound::class => new RegisterUser(self::admin(), self::ANA, 'ana@empresa.es', 'Ana', 'ROLE_USER', self::PASSWORD, ['019b0a3c-0000-7000-8000-0000000000ff']),
        ] as $expected => $command) {
            try {
                $this->dispatch($command);
                self::fail('Se esperaba '.$expected);
            } catch (\Throwable $e) {
                self::assertInstanceOf($expected, $e);
            }
        }

        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM users'));
        self::assertSame([], $this->events->all());
    }

    public function testRegisterRejectsInactiveDepartment(): void
    {
        $this->dispatch(new DeactivateDepartment(self::admin(), self::TALLER));

        $this->expectException(DepartmentInactive::class);

        $this->registerUser(self::ANA, 'ana@empresa.es', [self::TALLER]);
    }

    public function testReassignDepartmentsPublishesBeforeAndAfter(): void
    {
        $this->registerUser(self::ANA, 'ana@empresa.es', [self::DIR, self::COM]);
        $this->events->clear();

        $this->dispatch(new ReassignUserDepartments(self::admin(), self::ANA, [self::TALLER, self::COM, self::TALLER]));

        self::assertSame([self::COM, self::TALLER], $this->connection->fetchFirstColumn('SELECT department_id FROM user_departments WHERE user_id = ? ORDER BY department_id', [self::ANA]));
        $event = $this->events->single(UserDepartmentsReassigned::class);
        self::assertSame([self::DIR, self::COM], $event->previousDepartmentIds);
        self::assertSame([self::COM, self::TALLER], $event->newDepartmentIds);
        self::assertSame([self::TALLER], $event->addedDepartmentIds());
        self::assertSame([self::DIR], $event->removedDepartmentIds());
    }

    public function testReassignWithSameSetPublishesNothing(): void
    {
        $this->registerUser(self::ANA, 'ana@empresa.es', [self::DIR, self::COM]);
        $this->events->clear();

        $this->dispatch(new ReassignUserDepartments(self::admin(), self::ANA, [self::COM, self::DIR]));

        self::assertSame([], $this->events->all());
    }

    public function testReassignRejectsInactiveDepartmentWithoutChanges(): void
    {
        $this->registerUser(self::ANA, 'ana@empresa.es', [self::DIR]);
        $this->dispatch(new DeactivateDepartment(self::admin(), self::TALLER));
        $this->events->clear();

        try {
            $this->dispatch(new ReassignUserDepartments(self::admin(), self::ANA, [self::COM, self::TALLER]));
            self::fail('Se esperaba DepartmentInactive.');
        } catch (DepartmentInactive) {
        }

        self::assertSame([self::DIR], $this->connection->fetchFirstColumn('SELECT department_id FROM user_departments WHERE user_id = ?', [self::ANA]));
        self::assertSame([], $this->events->all());
    }

    public function testUpdateProfilePublishesRoleChangeOnly(): void
    {
        $this->registerUser(self::ANA, 'ana@empresa.es', []);
        $this->events->clear();

        $this->dispatch(new UpdateUserProfile(self::admin(), self::ANA, 'Ana García', 'ROLE_USER'));
        self::assertSame([], $this->events->all(), 'Cambiar solo el nombre no publica eventos.');
        self::assertSame('Ana García', $this->connection->fetchOne('SELECT full_name FROM users WHERE id = ?', [self::ANA]));

        $this->dispatch(new UpdateUserProfile(self::admin(), self::ANA, 'Ana García', 'ROLE_ADMIN'));
        $event = $this->events->single(UserRoleChanged::class);
        self::assertSame(['ROLE_USER', 'ROLE_ADMIN'], [$event->previousRole, $event->newRole]);
    }

    public function testAdminCannotDemoteOrDeactivateThemselves(): void
    {
        $this->registerUser(self::ADMIN_ID, 'admin@empresa.es', [], 'ROLE_ADMIN');

        foreach ([
            new UpdateUserProfile(self::admin(), self::ADMIN_ID, 'Admin', 'ROLE_MANAGER'),
            new DeactivateUser(self::admin(), self::ADMIN_ID),
        ] as $command) {
            try {
                $this->dispatch($command);
                self::fail('Se esperaba AccessDenied.');
            } catch (AccessDenied $e) {
                self::assertStringContainsString('propia cuenta', $e->getMessage());
            }
        }

        self::assertSame(['role' => 'ROLE_ADMIN', 'active' => true], $this->connection->fetchAssociative('SELECT role, active FROM users WHERE id = ?', [self::ADMIN_ID]));
    }

    public function testDeactivateAndReactivateUser(): void
    {
        $this->registerUser(self::ANA, 'ana@empresa.es', []);
        $this->events->clear();

        $this->dispatch(new DeactivateUser(self::admin(), self::ANA));
        $this->dispatch(new DeactivateUser(self::admin(), self::ANA));
        self::assertFalse($this->connection->fetchOne('SELECT active FROM users WHERE id = ?', [self::ANA]));
        self::assertCount(1, $this->events->ofType(UserDeactivated::class));

        $this->dispatch(new ReactivateUser(self::admin(), self::ANA));
        self::assertTrue($this->connection->fetchOne('SELECT active FROM users WHERE id = ?', [self::ANA]));
        self::assertSame(self::ANA, $this->events->single(UserReactivated::class)->userId);
    }

    public function testResetPassword(): void
    {
        $this->registerUser(self::ANA, 'ana@empresa.es', []);
        $this->events->clear();

        $this->dispatch(new ResetUserPassword(self::admin(), self::ANA, 'otra-contraseña-larga'));

        $hash = $this->connection->fetchOne('SELECT password_hash FROM users WHERE id = ?', [self::ANA]);
        self::assertIsString($hash);
        self::assertTrue(password_verify('otra-contraseña-larga', $hash));
        self::assertFalse(password_verify(self::PASSWORD, $hash));
        self::assertSame(self::ANA, $this->events->single(UserPasswordReset::class)->userId);
    }

    public function testCommandsOnUnknownUserFail(): void
    {
        $this->expectException(UserNotFound::class);

        $this->dispatch(new ReactivateUser(self::admin(), self::LUIS));
    }

    public function testPlainPasswordIsHiddenFromDumps(): void
    {
        $dump = print_r(new ResetUserPassword(self::admin(), self::ANA, 'secreto-que-no-debe-salir'), true);

        self::assertStringNotContainsString('secreto-que-no-debe-salir', $dump);
    }

    public function testListAndGetUsers(): void
    {
        $this->registerUser(self::ANA, 'ana@empresa.es', [self::DIR, self::COM], 'ROLE_MANAGER');
        $this->registerUser(self::LUIS, 'luis@empresa.es', [self::TALLER]);
        $this->registerUser('019b0a3c-0000-7000-8000-0000000000a3', 'marta_x@empresa.es', []);
        $this->dispatch(new DeactivateUser(self::admin(), self::LUIS));

        $page = $this->ask(new ListUsers(self::admin()));
        self::assertSame(3, $page->total);
        self::assertSame(['ana@empresa.es', 'luis@empresa.es', 'marta_x@empresa.es'], array_map(static fn ($u): string => $u->email, $page->items));
        self::assertSame(['COM', 'DIR'], array_map(static fn ($d): string => $d->code, $page->items[0]->departments));

        self::assertSame(['luis@empresa.es'], $this->emails(new ListUsers(self::admin(), departmentId: self::TALLER)));
        self::assertSame(['ana@empresa.es'], $this->emails(new ListUsers(self::admin(), role: 'ROLE_MANAGER')));
        self::assertSame(['luis@empresa.es'], $this->emails(new ListUsers(self::admin(), active: false)));
        self::assertSame(['marta_x@empresa.es'], $this->emails(new ListUsers(self::admin(), search: 'A_X')));

        $second = $this->ask(new ListUsers(self::admin(), page: 2, perPage: 2));
        self::assertSame(['marta_x@empresa.es'], array_map(static fn ($u): string => $u->email, $second->items));
        self::assertSame(2, $second->pageCount());

        $view = $this->ask(new GetUser(self::admin(), self::ANA));
        self::assertSame('ROLE_MANAGER', $view->role);
        self::assertTrue($view->active);
        self::assertEquals(self::now(), $view->createdAt);
    }

    public function testGetUnknownUserFails(): void
    {
        $this->expectException(UserNotFound::class);

        $this->ask(new GetUser(self::admin(), self::LUIS));
    }

    /**
     * @return list<string>
     */
    private function emails(ListUsers $query): array
    {
        return array_map(static fn ($u): string => $u->email, $this->ask($query)->items);
    }
}
