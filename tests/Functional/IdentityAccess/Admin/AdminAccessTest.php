<?php

declare(strict_types=1);

namespace App\Tests\Functional\IdentityAccess\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

/**
 * Criterio 4 de terminado: quien no es administrador recibe 403 en toda la
 * administración, incluidas las rutas internas de los Live Components.
 */
final class AdminAccessTest extends AdminWebTestCase
{
    private const array ADMIN_URLS = [
        '/admin',
        '/admin/departments',
        '/admin/departments/new',
        '/admin/departments/'.self::COM.'/edit',
        '/admin/users',
        '/admin/users/new',
        '/admin/users/'.self::ANA.'/edit',
        '/admin/_components/DepartmentTable',
        '/admin/_components/DepartmentForm',
        '/admin/_components/UserTable',
        '/admin/_components/UserForm',
        '/admin/_components/UserDepartmentAssignment',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonAdmins(): iterable
    {
        yield 'ROLE_USER' => ['ana@empresa.es'];
        yield 'ROLE_MANAGER' => ['marta@empresa.es'];
    }

    #[DataProvider('nonAdmins')]
    public function testNonAdminsGetForbiddenOnEveryAdminUrl(string $email): void
    {
        $this->logIn($email, self::PASSWORD);

        foreach (self::ADMIN_URLS as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    #[DataProvider('nonAdmins')]
    public function testNonAdminsCannotRunLiveActionsOrPostForms(string $email): void
    {
        $this->logIn($email, self::PASSWORD);

        $this->client->request('POST', '/admin/_components/UserTable/toggleActive', ['data' => json_encode(['props' => [], 'args' => ['id' => self::ANA]])]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/departments/new', ['department' => ['code' => 'HACK', 'name' => 'Hack']]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/users/'.self::ANA.'/password', []);
        self::assertResponseStatusCodeSame(403);

        self::assertFalse($this->connection()->fetchOne("SELECT 1 FROM departments WHERE code = 'HACK'"));
    }

    /**
     * Con props válidas (firmadas por el servidor) la petición llega a
     * hidratar el componente: aun así se deniega.
     *
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function liveRequests(): iterable
    {
        foreach (['ana@empresa.es', 'marta@empresa.es'] as $email) {
            yield $email.' DepartmentTable render' => [$email, 'DepartmentTable', []];
            yield $email.' UserTable render' => [$email, 'UserTable', []];
            yield $email.' DepartmentForm render' => [$email, 'DepartmentForm', []];
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('liveRequests')]
    public function testNonAdminsAreDeniedWithValidComponentProps(string $email, string $component, array $data): void
    {
        $this->logIn($email, self::PASSWORD);
        $live = $this->createLiveComponent($component, $data, $this->client);
        // TestLiveComponent desactiva catchExceptions al construirse; sin
        // reactivarlo, la denegación llegaría como excepción y no como 403.
        $this->client->catchExceptions(true);
        $live->response();

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnonymousVisitorsAreSentToLogin(): void
    {
        foreach (['/admin/departments', '/admin/users', '/admin/_components/UserTable'] as $url) {
            $this->client->request('GET', $url);
            self::assertRedirectsToLogin($this->client);
        }
    }

    public function testAdminCanOpenTheAdministration(): void
    {
        $this->logInAsAdmin();

        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/users');

        foreach (['/admin/users', '/admin/departments', '/admin/users/new', '/admin/departments/new'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }

        self::assertSelectorExists('nav a[href="/admin/users"]');
        self::assertSelectorExists('nav a[href="/admin/departments"]');
        self::assertSelectorExists('nav a[href="/cuenta"]');
        self::assertSelectorTextContains('.admin-session', 'Cerrar sesión');
    }

    public function testComponentsAreNotServedOutsideAdmin(): void
    {
        $this->logInAsAdmin();

        $this->client->request('GET', '/_components/DepartmentTable');
        self::assertResponseStatusCodeSame(404);
    }

    public function testUnknownIdsGiveNotFound(): void
    {
        $this->logInAsAdmin();

        $this->client->request('GET', '/admin/users/019b0a3c-0000-7000-8000-00000000ffff/edit');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/departments/019b0a3c-0000-7000-8000-00000000ffff/edit');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/departments/no-es-un-uuid/edit');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Segunda barrera por si la ruta de los componentes deja de estar bajo
     * /admin: cada componente exige ROLE_ADMIN por sí mismo.
     */
    public function testEveryLiveComponentRequiresRoleAdmin(): void
    {
        $directory = \dirname(__DIR__, 4).'/src/IdentityAccess/Infrastructure/Ui/Component';
        $files = glob($directory.'/*.php') ?: [];
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $class = 'App\\IdentityAccess\\Infrastructure\\Ui\\Component\\'.basename($file, '.php');
            self::assertTrue(class_exists($class), $class);
            $reflection = new \ReflectionClass($class);
            if ([] === $reflection->getAttributes(AsLiveComponent::class)) {
                continue;
            }

            $roles = array_map(
                static fn (\ReflectionAttribute $a): mixed => $a->newInstance()->attribute,
                $reflection->getAttributes(IsGranted::class),
            );
            self::assertSame(['ROLE_ADMIN'], $roles, $class);
        }
    }
}
