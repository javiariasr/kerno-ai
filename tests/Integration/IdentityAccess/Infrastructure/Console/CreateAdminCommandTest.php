<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess\Infrastructure\Console;

use App\IdentityAccess\Infrastructure\Security\SecurityUser;
use App\Tests\Integration\AuditCompliance\AuditLogRows;
use App\Tests\Integration\IdentityAccess\IdentityAccessKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

final class CreateAdminCommandTest extends IdentityAccessKernelTestCase
{
    private const string PASSWORD = 'contraseña-larga-1';

    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();
        \assert(null !== self::$kernel);
        $this->tester = new CommandTester((new Application(self::$kernel))->find('kerno:identity:create-admin'));
    }

    public function testCreatesAnAdminFromOptionsAndAuditsItWithAnAnonymousActor(): void
    {
        $exitCode = $this->tester->execute(
            ['--email' => ' Admin@Empresa.es ', '--name' => 'Administración', '--password' => self::PASSWORD],
            ['interactive' => false],
        );

        self::assertSame(Command::SUCCESS, $exitCode, $this->tester->getDisplay());
        self::assertStringContainsString('Administrador admin@empresa.es creado', $this->tester->getDisplay());

        $user = $this->connection->fetchAssociative("SELECT id, role, active, full_name, password_hash FROM users WHERE email = 'admin@empresa.es'");
        self::assertIsArray($user);
        self::assertSame(['ROLE_ADMIN', true, 'Administración'], [$user['role'], $user['active'], $user['full_name']]);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM user_departments WHERE user_id = ?', [$user['id']]));

        $hashers = self::getContainer()->get('security.password_hasher_factory');
        \assert($hashers instanceof PasswordHasherFactoryInterface);
        self::assertTrue($hashers->getPasswordHasher(SecurityUser::class)->verify((string) $user['password_hash'], self::PASSWORD));

        $row = AuditLogRows::single($this->connection, 'USER_REGISTERED');
        self::assertNull($row['user_id']);
        self::assertNull($row['user_email']);
        self::assertSame([], $row['department_ids_snapshot']);
        self::assertSame($user['id'], $row['resource_id']);
        self::assertSame('admin@empresa.es', $row['metadata']['email']);
        self::assertSame('ROLE_ADMIN', $row['metadata']['role']);
        self::assertSame([], $row['metadata']['department_ids']);
    }

    public function testAsksForMissingDataAndHidesThePassword(): void
    {
        $this->tester->setInputs(['admin@empresa.es', 'Administración', self::PASSWORD, self::PASSWORD]);

        $exitCode = $this->tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode, $this->tester->getDisplay());
        self::assertStringNotContainsString(self::PASSWORD, $this->tester->getDisplay());
        self::assertSame('ROLE_ADMIN', $this->connection->fetchOne("SELECT role FROM users WHERE email = 'admin@empresa.es'"));
    }

    public function testMismatchedPasswordsAbortWithoutCreatingAnything(): void
    {
        $this->tester->setInputs(['admin@empresa.es', 'Administración', self::PASSWORD, 'otra-contraseña-larga']);

        try {
            $this->tester->execute([]);
            self::fail('Se esperaba que las contraseñas distintas abortaran el comando.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Las contraseñas no coinciden.', $e->getMessage());
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM users'));
    }

    public function testRejectsADuplicatedEmail(): void
    {
        $options = ['--email' => 'admin@empresa.es', '--name' => 'Administración', '--password' => self::PASSWORD];
        self::assertSame(Command::SUCCESS, $this->tester->execute($options, ['interactive' => false]));

        $exitCode = $this->tester->execute(['--email' => 'ADMIN@empresa.es'] + $options, ['interactive' => false]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('admin@empresa.es', $this->tester->getDisplay());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM users'));
        self::assertCount(1, AuditLogRows::all($this->connection, 'USER_REGISTERED'));
    }

    public function testRejectsAWeakPassword(): void
    {
        $exitCode = $this->tester->execute(
            ['--email' => 'admin@empresa.es', '--name' => 'Administración', '--password' => 'corta'],
            ['interactive' => false],
        );

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('12', $this->tester->getDisplay());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM users'));
        self::assertSame([], AuditLogRows::all($this->connection));
    }

    public function testRejectsAnInvalidEmail(): void
    {
        $exitCode = $this->tester->execute(
            ['--email' => 'no-es-un-email', '--name' => 'Administración', '--password' => self::PASSWORD],
            ['interactive' => false],
        );

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM users'));
    }

    public function testNonInteractiveRunRequiresEveryOption(): void
    {
        $exitCode = $this->tester->execute(['--email' => 'admin@empresa.es'], ['interactive' => false]);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString('--name, --password', $this->tester->getDisplay());
    }
}
