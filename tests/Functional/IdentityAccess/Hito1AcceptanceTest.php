<?php

declare(strict_types=1);

namespace App\Tests\Functional\IdentityAccess;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\User\Query\GetUser;
use App\IdentityAccess\Application\User\View\UserView;
use App\IdentityAccess\Domain\User\Role;
use App\Shared\Infrastructure\Bus\MessengerQueryBus;
use App\Tests\Integration\AuditCompliance\AuditLogRows;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Criterios de aceptación del Hito 1 (docs/hitos/hito_1_identidad_departamentos_y_seguridad.md,
 * sección 3), recorridos de principio a fin sobre una base de datos vacía:
 * primer arranque por consola y todo lo demás desde la interfaz web.
 */
final class Hito1AcceptanceTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private const string ADMIN_EMAIL = 'admin@empresa.es';
    private const string ADMIN_PASSWORD = 'admin-contraseña-larga';
    private const string CARLOS_EMAIL = 'carlos@empresa.es';
    private const string LUCIA_EMAIL = 'lucia@empresa.es';
    private const string USER_PASSWORD = 'usuario-contraseña-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Los contadores de login_throttling sobreviven entre tests.
        $rateLimiterCache = self::getContainer()->get('cache.rate_limiter');
        \assert($rateLimiterCache instanceof CacheInterface && method_exists($rateLimiterCache, 'clear'));
        $rateLimiterCache->clear();
    }

    public function testHito1FromFirstBootToAudit(): void
    {
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT count(*) FROM users'), 'Se parte de una base de datos vacía.');

        // Primer arranque: el administrador inicial se crea por consola.
        $adminId = $this->createAdminFromConsole();
        $this->logIn(self::ADMIN_EMAIL, self::ADMIN_PASSWORD);

        // Criterio 1: tres departamentos y dos usuarios con departamentos
        // distintos, todo desde /admin.
        $direccion = $this->createDepartmentFromUi('direccion', 'Dirección');
        $comercial = $this->createDepartmentFromUi('COMERCIAL', 'Comercial');
        $taller = $this->createDepartmentFromUi('Taller', 'Taller');
        $carlosId = $this->createUserFromUi(self::CARLOS_EMAIL, 'Carlos Ruiz', 'ROLE_USER', [$comercial]);
        $luciaId = $this->createUserFromUi(self::LUCIA_EMAIL, 'Lucía Gómez', 'ROLE_MANAGER', [$taller]);
        // El administrador se asigna Dirección: sin departamentos no tendría
        // acceso a ninguno (no hay bypass por ROLE_ADMIN).
        $this->reassignFromUi($adminId, [$direccion]);

        $crawler = $this->client->request('GET', '/admin/departments');
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['COMERCIAL', 'DIRECCION', 'TALLER'],
            $crawler->filter('[data-test="department-row"] td:first-child')->each(static fn ($td): string => $td->text()),
        );

        $crawler = $this->client->request('GET', '/admin/users');
        $rows = [];
        $crawler->filter('[data-test="user-row"]')->each(static function ($row) use (&$rows): void {
            $cells = $row->filter('td');
            $rows[$cells->eq(1)->text()] = $cells->eq(3)->text();
        });
        self::assertSame(['admin@empresa.es' => 'DIRECCION', 'carlos@empresa.es' => 'COMERCIAL', 'lucia@empresa.es' => 'TALLER'], $rows);

        // Criterio 2: Carlos tiene sesión abierta; el administrador le
        // cambia Comercial por Taller y su siguiente petición ya lo refleja,
        // sin volver a iniciar sesión.
        $adminSession = $this->saveSession();
        $this->logIn(self::CARLOS_EMAIL, self::USER_PASSWORD);
        self::assertSame([$comercial], $this->authorizedDepartmentsOnAccountPage());
        $carlosSession = $this->saveSession();

        $this->restoreSession($adminSession);
        $preview = $this->reassignFromUi($carlosId, [$taller]);
        self::assertStringContainsString('+Taller', $preview);
        self::assertStringContainsString('−Comercial', $preview);

        $this->restoreSession($carlosSession);
        self::assertSame([$taller], $this->authorizedDepartmentsOnAccountPage());

        // Criterio 3: el cambio queda en audit_logs con el actor, su
        // snapshot de departamentos y el antes/después.
        $assignments = array_values(array_filter(
            AuditLogRows::all($this->connection(), 'DEPARTMENT_ASSIGNED'),
            static fn (array $row): bool => $row['resource_id'] === $carlosId,
        ));
        self::assertCount(1, $assignments);
        $row = $assignments[0];
        self::assertSame($adminId, $row['user_id']);
        self::assertSame(self::ADMIN_EMAIL, $row['user_email']);
        self::assertSame([$direccion], $row['department_ids_snapshot']);
        // assertEquals: jsonb no conserva el orden de las claves.
        self::assertEquals([
            'previous_department_ids' => [$comercial],
            'new_department_ids' => [$taller],
            'added_department_ids' => [$taller],
            'removed_department_ids' => [$comercial],
        ], $row['metadata']);
        $this->assertAuditRowCannotBeChanged($row['event_id']);

        $registration = array_values(array_filter(
            AuditLogRows::all($this->connection(), 'USER_REGISTERED'),
            static fn (array $row): bool => $row['resource_id'] === $adminId,
        ));
        self::assertCount(1, $registration);
        self::assertNull($registration[0]['user_id'], 'El alta por consola no tiene actor.');

        // Criterio 4: sin ROLE_ADMIN no se accede ni se opera. Carlos sigue
        // con su sesión (ROLE_USER); Lucía es ROLE_MANAGER.
        $this->assertCannotUseAdministration($luciaId);
        $this->client->getCookieJar()->clear();
        $this->logIn(self::LUCIA_EMAIL, self::USER_PASSWORD);
        $this->assertCannotUseAdministration($carlosId);
    }

    private function createAdminFromConsole(): string
    {
        $tester = new CommandTester((new Application($this->client->getKernel()))->find('kerno:identity:create-admin'));
        $exitCode = $tester->execute(
            ['--email' => self::ADMIN_EMAIL, '--name' => 'Administración', '--password' => self::ADMIN_PASSWORD],
            ['interactive' => false],
        );
        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());

        return $this->idOf('users', 'email', self::ADMIN_EMAIL);
    }

    private function createDepartmentFromUi(string $code, string $name): string
    {
        $this->client->request('GET', '/admin/departments/new');
        $this->client->submitForm('Crear departamento', ['department[code]' => $code, 'department[name]' => $name]);
        self::assertResponseRedirects('/admin/departments', 303);

        return $this->idOf('departments', 'code', mb_strtoupper($code));
    }

    /**
     * @param list<string> $departmentIds
     */
    private function createUserFromUi(string $email, string $fullName, string $role, array $departmentIds): string
    {
        $crawler = $this->client->request('GET', '/admin/users/new');
        $form = $crawler->selectButton('Crear usuario')->form([
            'user_create[email]' => $email,
            'user_create[fullName]' => $fullName,
            'user_create[role]' => $role,
            'user_create[plainPassword][first]' => self::USER_PASSWORD,
            'user_create[plainPassword][second]' => self::USER_PASSWORD,
        ]);
        // Las casillas de departamentos se marcan por valor.
        $values = $form->getPhpValues();
        $values['user_create']['departmentIds'] = $departmentIds;
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects('/admin/users', 303);

        return $this->idOf('users', 'email', $email);
    }

    /**
     * Reasigna con el componente de la ficha de usuario y devuelve la
     * vista previa que se mostraba antes de guardar.
     *
     * @param list<string> $departmentIds
     */
    private function reassignFromUi(string $userId, array $departmentIds): string
    {
        $this->client->request('GET', '/admin/users/'.$userId.'/edit');
        self::assertResponseIsSuccessful();

        $component = $this->createLiveComponent('UserDepartmentAssignment', ['user' => $this->userView($userId)], $this->client);
        $component->set('selected', $departmentIds);
        $preview = $component->render()->crawler()->filter('[data-test="assignment-preview"]')->text();
        $component->call('save');
        self::assertStringContainsString('Departamentos actualizados.', $component->render()->crawler()->filter('[data-test="message"]')->text());

        // TestLiveComponent desactiva catchExceptions; el resto del
        // recorrido necesita respuestas 403 en lugar de excepciones.
        $this->client->catchExceptions(true);

        return $preview;
    }

    /**
     * @return list<string>
     */
    private function authorizedDepartmentsOnAccountPage(): array
    {
        $crawler = $this->client->request('GET', '/cuenta');
        self::assertResponseIsSuccessful('La sesión sigue abierta: no hay que volver a iniciar sesión.');

        return $crawler->filter('[data-test="department"]')->each(static fn ($li): string => $li->text());
    }

    private function assertCannotUseAdministration(string $otherUserId): void
    {
        foreach (['/admin', '/admin/departments', '/admin/departments/new', '/admin/users', '/admin/users/new', '/admin/users/'.$otherUserId.'/edit', '/admin/_components/UserTable'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }

        $departments = (int) $this->connection()->fetchOne('SELECT count(*) FROM departments');
        $this->client->request('POST', '/admin/departments/new', ['department' => ['code' => 'INTRUSO', 'name' => 'Intruso']]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/users/'.$otherUserId.'/password', ['password_reset' => ['plainPassword' => ['first' => 'x', 'second' => 'x']]]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/_components/UserTable/toggleActive', ['data' => json_encode(['props' => [], 'args' => ['id' => $otherUserId]])]);
        self::assertResponseStatusCodeSame(403);

        self::assertSame($departments, (int) $this->connection()->fetchOne('SELECT count(*) FROM departments'));
        self::assertTrue((bool) $this->connection()->fetchOne('SELECT active FROM users WHERE id = ?', [$otherUserId]));
    }

    private function assertAuditRowCannotBeChanged(string $eventId): void
    {
        // Savepoint: el error de PostgreSQL invalidaría la transacción del
        // test y con ella el resto del recorrido.
        $connection = $this->connection();
        $connection->createSavepoint('audit_update');
        try {
            $connection->executeStatement("UPDATE audit_logs SET metadata_json = '{}' WHERE event_id = ?", [$eventId]);
            self::fail('audit_logs debería rechazar el UPDATE.');
        } catch (DbalException $e) {
            self::assertStringContainsString('audit_logs es de solo inserción', $e->getMessage());
        } finally {
            $connection->rollbackSavepoint('audit_update');
        }
    }

    private function logIn(string $email, string $password): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Entrar', ['email' => $email, 'password' => $password]);
        self::assertResponseRedirects('/cuenta');
    }

    /**
     * @return list<Cookie>
     */
    private function saveSession(): array
    {
        $cookies = array_values($this->client->getCookieJar()->all());
        $this->client->getCookieJar()->clear();

        return $cookies;
    }

    /**
     * @param list<Cookie> $cookies
     */
    private function restoreSession(array $cookies): void
    {
        $this->client->getCookieJar()->clear();
        foreach ($cookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
    }

    private function userView(string $userId): UserView
    {
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $admin = SecurityContext::create($this->idOf('users', 'email', self::ADMIN_EMAIL), self::ADMIN_EMAIL, Role::Admin, []);

        return (new MessengerQueryBus($bus))->ask(new GetUser($admin, $userId));
    }

    private function idOf(string $table, string $column, string $value): string
    {
        $id = $this->connection()->fetchOne(\sprintf('SELECT id FROM %s WHERE %s = ?', $table, $column), [$value]);
        self::assertIsString($id, \sprintf('No existe %s.%s = %s', $table, $column, $value));

        return $id;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
