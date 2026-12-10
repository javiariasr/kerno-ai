<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Application;

use App\IdentityAccess\Application\Department\Command\CreateDepartment;
use App\IdentityAccess\Application\Department\Command\DeactivateDepartment;
use App\IdentityAccess\Application\Department\Command\ReactivateDepartment;
use App\IdentityAccess\Application\Department\Command\UpdateDepartment;
use App\IdentityAccess\Application\Department\Query\GetDepartment;
use App\IdentityAccess\Application\Department\Query\ListDepartments;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\IdentityAccess\Application\User\Command\ReactivateUser;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\IdentityAccess\Application\User\Command\ResetUserPassword;
use App\IdentityAccess\Application\User\Command\UpdateUserProfile;
use App\IdentityAccess\Application\User\Query\GetUser;
use App\IdentityAccess\Application\User\Query\ListUsers;
use App\Shared\Application\Bus\Command;
use App\Shared\Application\Bus\Query;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Defensa en profundidad: aunque el firewall ya restrinja /admin, ningún caso
 * de uso de administración se ejecuta sin ROLE_ADMIN.
 */
final class AdminOnlyUseCasesTest extends ApplicationTestCase
{
    private const string DEP = '019b0a3c-0000-7000-8000-0000000000d1';
    private const string USR = '019b0a3c-0000-7000-8000-0000000000a1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createDepartment(self::DEP, 'COM', 'Comercial');
        $this->registerUser(self::USR, 'ana@empresa.es', [self::DEP]);
        $this->events->clear();
    }

    /**
     * @param \Closure(SecurityContext): (Command|Query<mixed>) $message
     */
    #[DataProvider('adminOnlyMessages')]
    public function testNonAdminIsDenied(\Closure $message): void
    {
        foreach ([self::manager(), self::employee()] as $actor) {
            $before = $this->snapshot();
            try {
                $built = $message($actor);
                $built instanceof Command ? $this->dispatch($built) : $this->ask($built);
                self::fail(\sprintf('%s no debería permitir %s.', $built::class, $actor->role));
            } catch (AccessDenied $e) {
                self::assertStringContainsString('ROLE_ADMIN', $e->getMessage());
            }

            self::assertSame($before, $this->snapshot(), 'Nada cambia en la base de datos.');
            self::assertSame([], $this->events->all(), 'No se publica ningún evento.');
        }
    }

    /**
     * @return iterable<string, array{\Closure(SecurityContext): (Command|Query<mixed>)}>
     */
    public static function adminOnlyMessages(): iterable
    {
        $other = '019b0a3c-0000-7000-8000-0000000000d9';
        yield 'CreateDepartment' => [static fn (SecurityContext $a) => new CreateDepartment($a, $other, 'TALLER', 'Taller')];
        yield 'UpdateDepartment' => [static fn (SecurityContext $a) => new UpdateDepartment($a, self::DEP, 'Ventas')];
        yield 'DeactivateDepartment' => [static fn (SecurityContext $a) => new DeactivateDepartment($a, self::DEP)];
        yield 'ReactivateDepartment' => [static fn (SecurityContext $a) => new ReactivateDepartment($a, self::DEP)];
        yield 'RegisterUser' => [static fn (SecurityContext $a) => new RegisterUser($a, '019b0a3c-0000-7000-8000-0000000000a9', 'x@empresa.es', 'X', 'ROLE_ADMIN', self::PASSWORD, [])];
        yield 'UpdateUserProfile' => [static fn (SecurityContext $a) => new UpdateUserProfile($a, self::USR, 'Ana', 'ROLE_ADMIN')];
        yield 'ReassignUserDepartments' => [static fn (SecurityContext $a) => new ReassignUserDepartments($a, self::USR, [])];
        yield 'DeactivateUser' => [static fn (SecurityContext $a) => new DeactivateUser($a, self::USR)];
        yield 'ReactivateUser' => [static fn (SecurityContext $a) => new ReactivateUser($a, self::USR)];
        yield 'ResetUserPassword' => [static fn (SecurityContext $a) => new ResetUserPassword($a, self::USR, 'contraseña-nueva-123')];
        yield 'ListDepartments' => [static fn (SecurityContext $a) => new ListDepartments($a)];
        yield 'GetDepartment' => [static fn (SecurityContext $a) => new GetDepartment($a, self::DEP)];
        yield 'ListUsers' => [static fn (SecurityContext $a) => new ListUsers($a)];
        yield 'GetUser' => [static fn (SecurityContext $a) => new GetUser($a, self::USR)];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        return [
            'departments' => $this->connection->fetchAllAssociative('SELECT * FROM departments ORDER BY id'),
            'users' => $this->connection->fetchAllAssociative('SELECT * FROM users ORDER BY id'),
            'user_departments' => $this->connection->fetchAllAssociative('SELECT * FROM user_departments ORDER BY user_id, department_id'),
        ];
    }
}
