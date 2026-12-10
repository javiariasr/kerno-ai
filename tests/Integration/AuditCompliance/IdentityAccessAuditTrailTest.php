<?php

declare(strict_types=1);

namespace App\Tests\Integration\AuditCompliance;

use App\IdentityAccess\Application\Department\Command\CreateDepartment;
use App\IdentityAccess\Application\Department\Command\DeactivateDepartment;
use App\IdentityAccess\Application\Department\Command\ReactivateDepartment;
use App\IdentityAccess\Application\Department\Command\UpdateDepartment;
use App\IdentityAccess\Application\Event\DepartmentCreated;
use App\IdentityAccess\Application\Event\UserDepartmentsReassigned;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\IdentityAccess\Application\User\Command\ReactivateUser;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\IdentityAccess\Application\User\Command\ResetUserPassword;
use App\IdentityAccess\Application\User\Command\UpdateUserProfile;
use App\IdentityAccess\Domain\User\Role;
use App\Tests\Integration\IdentityAccess\Application\ApplicationTestCase;

/**
 * Cada caso de uso de IdentityAccess deja su fila en audit_logs dentro de la
 * misma transacción que el cambio.
 */
final class IdentityAccessAuditTrailTest extends ApplicationTestCase
{
    private const string DIR = '019b0a3c-0000-7000-8000-0000000000d1';
    private const string COM = '019b0a3c-0000-7000-8000-0000000000d2';
    private const string TALLER = '019b0a3c-0000-7000-8000-0000000000d3';
    private const string ANA = '019b0a3c-0000-7000-8000-0000000000a1';

    /**
     * Admin que también pertenece a DIR: su snapshot no está vacío.
     */
    private static function auditor(): SecurityContext
    {
        return SecurityContext::create(self::ADMIN_ID, 'admin@empresa.es', Role::Admin, [self::DIR]);
    }

    public function testDepartmentUseCasesAreAudited(): void
    {
        $this->dispatch(new CreateDepartment(self::auditor(), self::COM, 'COM', 'Comercial'));
        $this->dispatch(new UpdateDepartment(self::auditor(), self::COM, 'Ventas'));
        $this->dispatch(new DeactivateDepartment(self::auditor(), self::COM));
        $this->dispatch(new ReactivateDepartment(self::auditor(), self::COM));

        $created = AuditLogRows::single($this->connection, 'DEPARTMENT_CREATED');
        self::assertSame(self::COM, $created['resource_id']);
        self::assertSame(self::ADMIN_ID, $created['user_id']);
        self::assertSame('admin@empresa.es', $created['user_email']);
        self::assertSame([self::DIR], $created['department_ids_snapshot']);
        self::assertSame(['code' => 'COM', 'name' => 'Comercial'], $created['metadata']);
        self::assertEquals(self::now(), new \DateTimeImmutable($created['timestamp_utc']));

        self::assertSame(['code' => 'COM', 'new_name' => 'Ventas', 'previous_name' => 'Comercial'], self::sorted(AuditLogRows::single($this->connection, 'DEPARTMENT_UPDATED')['metadata']));
        self::assertSame(['code' => 'COM'], AuditLogRows::single($this->connection, 'DEPARTMENT_DEACTIVATED')['metadata']);
        self::assertSame(['code' => 'COM'], AuditLogRows::single($this->connection, 'DEPARTMENT_REACTIVATED')['metadata']);
    }

    public function testUserUseCasesAreAudited(): void
    {
        $this->createDepartment(self::DIR, 'DIR', 'Dirección');
        $this->createDepartment(self::COM, 'COM', 'Comercial');
        $this->createDepartment(self::TALLER, 'TALLER', 'Taller');

        $this->dispatch(new RegisterUser(self::auditor(), self::ANA, 'ana@empresa.es', 'Ana', 'ROLE_USER', self::PASSWORD, [self::COM]));
        $this->dispatch(new UpdateUserProfile(self::auditor(), self::ANA, 'Ana', 'ROLE_MANAGER'));
        $this->dispatch(new ReassignUserDepartments(self::auditor(), self::ANA, [self::TALLER, self::DIR]));
        $this->dispatch(new ResetUserPassword(self::auditor(), self::ANA, 'otra-contraseña-larga'));
        $this->dispatch(new DeactivateUser(self::auditor(), self::ANA));
        $this->dispatch(new ReactivateUser(self::auditor(), self::ANA));

        $registered = AuditLogRows::single($this->connection, 'USER_REGISTERED');
        self::assertSame(self::ANA, $registered['resource_id']);
        self::assertSame(['department_ids' => [self::COM], 'email' => 'ana@empresa.es', 'full_name' => 'Ana', 'role' => 'ROLE_USER'], self::sorted($registered['metadata']));
        self::assertArrayNotHasKey('password', $registered['metadata']);

        self::assertSame(['new_role' => 'ROLE_MANAGER', 'previous_role' => 'ROLE_USER'], self::sorted(AuditLogRows::single($this->connection, 'USER_ROLE_CHANGED')['metadata']));

        $assigned = AuditLogRows::single($this->connection, 'DEPARTMENT_ASSIGNED');
        self::assertSame(self::ANA, $assigned['resource_id']);
        self::assertSame(self::ADMIN_ID, $assigned['user_id']);
        self::assertSame([self::DIR], $assigned['department_ids_snapshot'], 'Snapshot de los departamentos de quien hizo el cambio.');
        self::assertSame([
            'added_department_ids' => [self::DIR, self::TALLER],
            'new_department_ids' => [self::DIR, self::TALLER],
            'previous_department_ids' => [self::COM],
            'removed_department_ids' => [self::COM],
        ], self::sorted($assigned['metadata']));

        foreach (['USER_PASSWORD_RESET', 'USER_DEACTIVATED', 'USER_REACTIVATED'] as $action) {
            $row = AuditLogRows::single($this->connection, $action);
            self::assertSame(self::ANA, $row['resource_id'], $action);
            self::assertSame([], $row['metadata'], $action);
        }
        self::assertStringNotContainsString('otra-contraseña-larga', (string) json_encode(AuditLogRows::all($this->connection)));
    }

    public function testNoChangeMeansNoAuditRow(): void
    {
        $this->createDepartment(self::COM, 'COM', 'Comercial');
        $before = \count(AuditLogRows::all($this->connection));

        $this->dispatch(new UpdateDepartment(self::auditor(), self::COM, 'Comercial'));
        $this->dispatch(new ReactivateDepartment(self::auditor(), self::COM));

        self::assertCount($before, AuditLogRows::all($this->connection));
    }

    public function testAuditRowIsRolledBackWithAFailedUseCase(): void
    {
        $this->events->failOn(DepartmentCreated::class);

        try {
            $this->dispatch(new CreateDepartment(self::auditor(), self::COM, 'COM', 'Comercial'));
            self::fail('Se esperaba el fallo simulado.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Fallo simulado', $e->getMessage());
        }

        self::assertSame([], AuditLogRows::all($this->connection), 'El auditor escribió la fila, pero se deshizo con el comando.');
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM departments'));
    }

    public function testDepartmentReassignmentIsAuditedEvenWhenItIsTheOnlyChange(): void
    {
        $this->createDepartment(self::DIR, 'DIR', 'Dirección');
        $this->registerUser(self::ANA, 'ana@empresa.es', []);
        $this->events->clear();

        $this->dispatch(new ReassignUserDepartments(self::auditor(), self::ANA, [self::DIR]));

        self::assertCount(1, $this->events->ofType(UserDepartmentsReassigned::class));
        self::assertSame([self::DIR], AuditLogRows::single($this->connection, 'DEPARTMENT_ASSIGNED')['metadata']['added_department_ids']);
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $metadata): array
    {
        ksort($metadata);

        return $metadata;
    }
}
