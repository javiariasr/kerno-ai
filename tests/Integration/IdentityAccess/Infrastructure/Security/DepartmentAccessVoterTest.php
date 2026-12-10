<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Application\Department\Command\DeactivateDepartment;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\IdentityAccess\Infrastructure\Security\CurrentSecurityContextProvider;
use App\IdentityAccess\Infrastructure\Security\Voter\DepartmentAccessVoter;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class DepartmentAccessVoterTest extends SecurityTestCase
{
    private AuthorizationCheckerInterface $authorization;

    protected function setUp(): void
    {
        parent::setUp();
        $authorization = self::getContainer()->get('security.authorization_checker');
        \assert($authorization instanceof AuthorizationCheckerInterface);
        $this->authorization = $authorization;
    }

    public function testMemberIsGrantedOnlyItsActiveDepartments(): void
    {
        $this->logInAs('ana@empresa.es');

        self::assertTrue($this->authorization->isGranted('DEPARTMENT_ACCESS', self::COM));
        self::assertTrue($this->authorization->isGranted('DEPARTMENT_ACCESS', strtoupper(self::COM)));
        self::assertFalse($this->authorization->isGranted('DEPARTMENT_ACCESS', self::DIR), 'No es miembro.');
        self::assertFalse($this->authorization->isGranted('DEPARTMENT_ACCESS', self::TALLER), 'Es miembro, pero el departamento está desactivado.');
    }

    public function testAdminWithoutDepartmentsIsDenied(): void
    {
        $this->logInAs('rosa@empresa.es');

        foreach ([self::DIR, self::COM, self::TALLER] as $departmentId) {
            self::assertFalse($this->authorization->isGranted('DEPARTMENT_ACCESS', $departmentId));
        }
        self::assertTrue($this->authorization->isGranted('ROLE_ADMIN'), 'Sí es administrador.');
    }

    public function testAdminIsGrantedOnlyThroughMembership(): void
    {
        $this->logInAs('pablo@empresa.es');

        self::assertTrue($this->authorization->isGranted('DEPARTMENT_ACCESS', self::DIR));
        self::assertFalse($this->authorization->isGranted('DEPARTMENT_ACCESS', self::COM));
    }

    public function testChangesApplyToTheNextRequest(): void
    {
        $this->logInAs('ana@empresa.es');
        self::assertTrue($this->authorization->isGranted('DEPARTMENT_ACCESS', self::COM));

        $this->dispatch(new ReassignUserDepartments(self::admin(), self::ANA, [self::DIR]));
        $this->dispatch(new DeactivateDepartment(self::admin(), self::COM));
        $this->nextRequest();

        self::assertFalse($this->authorization->isGranted('DEPARTMENT_ACCESS', self::COM));
        self::assertTrue($this->authorization->isGranted('DEPARTMENT_ACCESS', self::DIR));
    }

    public function testAnonymousAndUnrelatedVotes(): void
    {
        self::assertFalse($this->authorization->isGranted('DEPARTMENT_ACCESS', self::COM), 'Sin sesión.');

        $voter = self::getContainer()->get(DepartmentAccessVoter::class);
        \assert($voter instanceof DepartmentAccessVoter);
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), self::COM, ['DEPARTMENT_ACCESS']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(new NullToken(), self::COM, ['OTRO_PERMISO']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(new NullToken(), new \stdClass(), ['DEPARTMENT_ACCESS']));
    }

    /**
     * Lo que ocurre entre dos peticiones en el worker: kernel.reset vacía la
     * caché por petición del contexto.
     */
    private function nextRequest(): void
    {
        $provider = self::getContainer()->get(CurrentSecurityContextProvider::class);
        \assert($provider instanceof CurrentSecurityContextProvider);
        $provider->reset();
    }
}
