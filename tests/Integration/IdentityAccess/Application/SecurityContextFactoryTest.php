<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Application;

use App\IdentityAccess\Application\Department\Command\DeactivateDepartment;
use App\IdentityAccess\Application\Department\Command\ReactivateDepartment;
use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\Security\SecurityContextFactory;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\IdentityAccess\Application\User\Command\UpdateUserProfile;
use App\IdentityAccess\Infrastructure\Persistence\Dbal\DbalUserReadModel;

final class SecurityContextFactoryTest extends ApplicationTestCase
{
    private const string ANA = '019b0a3c-0000-7000-8000-0000000000a1';
    private const string DIR = '019b0a3c-0000-7000-8000-0000000000d1';
    private const string COM = '019b0a3c-0000-7000-8000-0000000000d2';
    private const string TALLER = '019b0a3c-0000-7000-8000-0000000000d3';

    private SecurityContextFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        // Aún no la usa ningún servicio (llegará con el punto 5), así que el
        // contenedor la elimina: se construye con su dependencia real.
        $this->factory = new SecurityContextFactory(new DbalUserReadModel($this->connection));

        $this->createDepartment(self::DIR, 'DIR', 'Dirección');
        $this->createDepartment(self::COM, 'COM', 'Comercial');
        $this->createDepartment(self::TALLER, 'TALLER', 'Taller');
        $this->registerUser(self::ANA, 'ana@empresa.es', [self::TALLER, self::DIR, self::COM]);
    }

    public function testBuildsContextFromCurrentState(): void
    {
        $context = $this->factory->forUser(strtoupper(self::ANA));

        self::assertSame(self::ANA, $context->userId);
        self::assertSame('ana@empresa.es', $context->email);
        self::assertSame(['ROLE_USER'], $context->roles);
        self::assertSame([self::DIR, self::COM, self::TALLER], $context->departmentIds);
    }

    public function testDeactivatedDepartmentDisappearsFromDepartmentIds(): void
    {
        $this->dispatch(new DeactivateDepartment(self::admin(), self::COM));

        $context = $this->factory->forUser(self::ANA);
        self::assertSame([self::DIR, self::TALLER], $context->departmentIds);
        self::assertFalse($context->hasDepartment(self::COM));

        $this->dispatch(new ReactivateDepartment(self::admin(), self::COM));
        self::assertTrue($this->factory->forUser(self::ANA)->hasDepartment(self::COM));
    }

    public function testReassignmentAppliesOnTheNextCall(): void
    {
        self::assertTrue($this->factory->forUser(self::ANA)->hasDepartment(self::DIR));

        $this->dispatch(new ReassignUserDepartments(self::admin(), self::ANA, [self::COM]));

        self::assertSame([self::COM], $this->factory->forUser(self::ANA)->departmentIds);
    }

    public function testRoleChangeAppliesOnTheNextCall(): void
    {
        $this->dispatch(new UpdateUserProfile(self::admin(), self::ANA, 'Ana', 'ROLE_ADMIN'));

        $context = $this->factory->forUser(self::ANA);
        self::assertTrue($context->isAdmin());
        self::assertSame([self::DIR, self::COM, self::TALLER], $context->departmentIds, 'Ser admin no añade departamentos.');
    }

    public function testInactiveUserHasNoContext(): void
    {
        $this->dispatch(new DeactivateUser(self::admin(), self::ANA));

        $this->expectException(NotAuthenticated::class);
        $this->expectExceptionMessage('desactivado');

        $this->factory->forUser(self::ANA);
    }

    public function testUnknownOrMalformedUserHasNoContext(): void
    {
        foreach (['019b0a3c-0000-7000-8000-0000000000ff', 'no-es-un-uuid'] as $userId) {
            try {
                $this->factory->forUser($userId);
                self::fail('Se esperaba NotAuthenticated.');
            } catch (NotAuthenticated) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
