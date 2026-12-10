<?php

declare(strict_types=1);

namespace App\Tests\Functional\IdentityAccess\Admin;

use App\IdentityAccess\Application\Event\UserDeactivated;
use App\IdentityAccess\Application\Event\UserDepartmentsReassigned;
use App\IdentityAccess\Application\Event\UserPasswordReset;
use App\IdentityAccess\Application\Event\UserRegistered;
use App\IdentityAccess\Application\Event\UserRoleChanged;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class UserAdminTest extends AdminWebTestCase
{
    private const string NEW_PASSWORD = 'otra-contraseña-larga';

    protected function setUp(): void
    {
        parent::setUp();
        $this->logInAsAdmin();
    }

    public function testAdminCreatesAUserWithDepartments(): void
    {
        $crawler = $this->client->request('GET', '/admin/users/new');
        $values = $crawler->selectButton('Crear usuario')->form([
            'user_create[email]' => 'Luis@Empresa.es',
            'user_create[fullName]' => 'Luis Pérez',
            'user_create[role]' => 'ROLE_MANAGER',
            'user_create[plainPassword][first]' => self::NEW_PASSWORD,
            'user_create[plainPassword][second]' => self::NEW_PASSWORD,
        ])->getPhpValues();
        $values['user_create']['departmentIds'] = [self::TAL, self::COM];
        $this->client->request('POST', '/admin/users/new', $values);

        self::assertResponseRedirects('/admin/users', 303);
        $registered = $this->events()->single(UserRegistered::class);
        self::assertSame(['COM', 'TAL'], $this->departmentCodesOf($registered->userId));
        self::assertSame('ROLE_MANAGER', $this->userView($registered->userId)->role);

        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert.is-success', 'Usuario Luis@Empresa.es creado.');

        $this->client->getCookieJar()->clear();
        $this->logIn('luis@empresa.es', self::NEW_PASSWORD);
        self::assertResponseRedirects('/cuenta');
    }

    public function testFailedCreationNeverEchoesThePassword(): void
    {
        $this->client->request('GET', '/admin/users/new');
        $this->client->submitForm('Crear usuario', [
            'user_create[email]' => 'ana@empresa.es',
            'user_create[fullName]' => 'Ana bis',
            'user_create[role]' => 'ROLE_USER',
            'user_create[plainPassword][first]' => self::NEW_PASSWORD,
            'user_create[plainPassword][second]' => self::NEW_PASSWORD,
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Ya existe un usuario con ese email.');
        self::assertStringNotContainsString(self::NEW_PASSWORD, (string) $this->client->getResponse()->getContent());
    }

    public function testShortOrMismatchedPasswordsAreRejected(): void
    {
        $this->client->request('GET', '/admin/users/new');
        $this->client->submitForm('Crear usuario', [
            'user_create[email]' => 'luis@empresa.es',
            'user_create[fullName]' => 'Luis',
            'user_create[role]' => 'ROLE_USER',
            'user_create[plainPassword][first]' => 'corta',
            'user_create[plainPassword][second]' => 'distinta',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Las contraseñas no coinciden.');
        self::assertSame([], $this->events()->all());
    }

    public function testAdminEditsNameAndRole(): void
    {
        $this->client->request('GET', '/admin/users/'.self::ANA.'/edit');
        self::assertSelectorTextContains('[data-test="user-email"]', 'ana@empresa.es');

        $this->client->submitForm('Guardar perfil', [
            'user_edit[fullName]' => 'Ana García',
            'user_edit[role]' => 'ROLE_MANAGER',
        ]);

        self::assertResponseRedirects('/admin/users/'.self::ANA.'/edit', 303);
        self::assertInstanceOf(UserRoleChanged::class, $this->events()->single(UserRoleChanged::class));
        $ana = $this->userView(self::ANA);
        self::assertSame(['Ana García', 'ROLE_MANAGER'], [$ana->fullName, $ana->role]);
    }

    public function testAdminCannotDemoteThemself(): void
    {
        $this->client->request('GET', '/admin/users/'.self::ADMIN.'/edit');
        $this->client->submitForm('Guardar perfil', ['user_edit[role]' => 'ROLE_USER']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'no puede');
        self::assertSame('ROLE_ADMIN', $this->userView(self::ADMIN)->role);
    }

    public function testAdminResetsAPassword(): void
    {
        $this->client->request('GET', '/admin/users/'.self::ANA.'/edit');
        $this->client->submitForm('Cambiar contraseña', [
            'password_reset[plainPassword][first]' => self::NEW_PASSWORD,
            'password_reset[plainPassword][second]' => self::NEW_PASSWORD,
        ]);

        self::assertResponseRedirects('/admin/users/'.self::ANA.'/edit', 303);
        self::assertInstanceOf(UserPasswordReset::class, $this->events()->single(UserPasswordReset::class));

        $this->client->getCookieJar()->clear();
        $this->logIn('ana@empresa.es', self::NEW_PASSWORD);
        self::assertResponseRedirects('/cuenta');
    }

    public function testAssignmentPreviewsChangesAndSavesThem(): void
    {
        $component = $this->liveComponent('UserDepartmentAssignment', ['user' => $this->userView(self::ANA)]);
        self::assertSelectorTextContainsIn($component, '[data-test="assignment-preview"]', 'Sin cambios pendientes.');

        // Ana está en Comercial: se marca Taller y se desmarca Comercial.
        $component->set('selected', [self::TAL]);
        $preview = $component->render()->crawler()->filter('[data-test="assignment-preview"]')->text();
        self::assertStringContainsString('+Taller', $preview);
        self::assertStringContainsString('−Comercial', $preview);
        self::assertSame(['COM'], $this->departmentCodesOf(self::ANA), 'Nada cambia hasta guardar.');

        $component->call('save');

        self::assertInstanceOf(UserDepartmentsReassigned::class, $this->events()->single(UserDepartmentsReassigned::class));
        self::assertSame(['TAL'], $this->departmentCodesOf(self::ANA));
        $rendered = $component->render()->crawler();
        self::assertStringContainsString('Departamentos actualizados.', $rendered->filter('[data-test="message"]')->text());
        self::assertStringContainsString('Sin cambios pendientes.', $rendered->filter('[data-test="assignment-preview"]')->text());
    }

    public function testAssignmentReportsInactiveDepartmentsInsteadOfFailing(): void
    {
        $component = $this->liveComponent('UserDepartmentAssignment', ['user' => $this->userView(self::ANA)]);
        $component->set('selected', [self::COM, 'no-es-un-uuid']);
        $component->call('save');

        self::assertStringContainsString('ya no existe', $component->render()->crawler()->filter('[data-test="error"]')->text());
        self::assertSame(['COM'], $this->departmentCodesOf(self::ANA));
    }

    public function testUserTableFiltersByDepartmentRoleAndStatus(): void
    {
        $component = $this->liveComponent('UserTable');
        self::assertCount(3, $this->rows($component));

        $component->set('departmentId', self::DIR);
        self::assertSame(['Administración', 'Marta'], $this->names($component));

        $component->set('role', 'ROLE_MANAGER');
        self::assertSame(['Marta'], $this->names($component));

        $component->set('departmentId', '')->set('role', '');
        $component->call('toggleActive', ['id' => self::ANA]);
        self::assertInstanceOf(UserDeactivated::class, $this->events()->single(UserDeactivated::class));

        $component->set('status', 'inactive');
        self::assertSame(['Ana'], $this->names($component));
        $component->set('status', 'active');
        self::assertSame(['Administración', 'Marta'], $this->names($component));

        // Valores manipulados en el navegador: se ignoran como filtro.
        $component->set('status', '')->set('role', 'ROLE_ROOT')->set('departmentId', 'x');
        self::assertCount(3, $this->rows($component));
    }

    public function testUserTablePaginatesByTwentyFive(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            $this->dispatch(new RegisterUser(
                self::admin(),
                \sprintf('019b0a3c-0000-7000-8000-0000000010%02d', $i),
                \sprintf('persona%02d@empresa.es', $i),
                \sprintf('Persona %02d', $i),
                'ROLE_USER',
                self::PASSWORD,
                [],
            ));
        }

        $component = $this->liveComponent('UserTable');
        self::assertCount(25, $this->rows($component));
        self::assertSelectorTextContainsIn($component, '[data-test="total"]', '28 usuarios · página 1 de 2');

        $component->call('goToPage', ['page' => 2]);
        self::assertCount(3, $this->rows($component));

        // Cambiar un filtro vuelve a la primera página.
        $component->set('query', 'persona');
        self::assertSelectorTextContainsIn($component, '[data-test="total"]', '25 usuarios · página 1 de 1');
    }

    public function testAdminCannotDeactivateThemselfFromTheTable(): void
    {
        $component = $this->liveComponent('UserTable');
        $component->call('toggleActive', ['id' => self::ADMIN]);

        self::assertStringContainsString('propia cuenta', $component->render()->crawler()->filter('[data-test="error"]')->text());
        self::assertTrue($this->userView(self::ADMIN)->active);
    }

    private function rows(TestLiveComponent $component): Crawler
    {
        return $component->render()->crawler()->filter('[data-test="user-row"]');
    }

    /**
     * @return list<string>
     */
    private function names(TestLiveComponent $component): array
    {
        return $this->rows($component)->each(static fn ($row): string => $row->filter('td')->first()->text());
    }

    private static function assertSelectorTextContainsIn(TestLiveComponent $component, string $selector, string $text): void
    {
        self::assertStringContainsString($text, $component->render()->crawler()->filter($selector)->text());
    }
}
