<?php

declare(strict_types=1);

namespace App\Tests\Functional\IdentityAccess\Admin;

use App\IdentityAccess\Application\Event\DepartmentCreated;
use App\IdentityAccess\Application\Event\DepartmentDeactivated;

final class DepartmentAdminTest extends AdminWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->logInAsAdmin();
    }

    public function testAdminCreatesADepartmentAndTheCodeIsUppercased(): void
    {
        $this->client->request('GET', '/admin/departments/new');
        $this->client->submitForm('Crear departamento', [
            'department[code]' => 'almacen_2',
            'department[name]' => 'Almacén',
        ]);

        self::assertResponseRedirects('/admin/departments', 303);
        self::assertInstanceOf(DepartmentCreated::class, $this->events()->single(DepartmentCreated::class));
        self::assertSame(
            'Almacén',
            $this->connection()->fetchOne("SELECT name FROM departments WHERE code = 'ALMACEN_2'"),
        );

        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert.is-success', 'Departamento ALMACEN_2 creado.');
        self::assertAnySelectorTextContains('[data-test="department-row"]', 'Almacén');
    }

    public function testDuplicatedCodeIsShownAsAFormError(): void
    {
        $this->client->request('GET', '/admin/departments/new');
        $this->client->submitForm('Crear departamento', [
            'department[code]' => 'tal',
            'department[name]' => 'Otro taller',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Ya existe un departamento con ese código.');
        self::assertSame(1, (int) $this->connection()->fetchOne("SELECT count(*) FROM departments WHERE code = 'TAL'"));
    }

    public function testInvalidCodeIsRejectedBeforeReachingTheDomain(): void
    {
        $this->client->request('GET', '/admin/departments/new');
        $this->client->submitForm('Crear departamento', [
            'department[code]' => 'Mal código',
            'department[name]' => 'Algo',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Entre 2 y 32 caracteres');
        self::assertSame([], $this->events()->all());
    }

    public function testEditingChangesTheNameButNeverTheCode(): void
    {
        $crawler = $this->client->request('GET', '/admin/departments/'.self::TAL.'/edit');
        self::assertSelectorExists('input[name="department[code]"][disabled]');
        self::assertSame('TAL', $crawler->filter('input[name="department[code]"]')->attr('value'));

        // Un navegador no envía campos deshabilitados; se fuerza el código
        // en la petición para comprobar que el servidor lo ignora.
        $form = $crawler->selectButton('Guardar cambios')->form();
        $values = $form->getPhpValues();
        $values['department']['name'] = 'Taller mecánico';
        $values['department']['code'] = 'HACK';
        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects('/admin/departments', 303);
        self::assertSame(
            ['code' => 'TAL', 'name' => 'Taller mecánico'],
            $this->connection()->fetchAssociative('SELECT code, name FROM departments WHERE id = ?', [self::TAL]),
        );
    }

    public function testDepartmentFormUppercasesTheCodeWhileTyping(): void
    {
        $component = $this->liveComponent('DepartmentForm');
        $component->submitForm(['department' => ['code' => 'taller_2']]);

        $input = $component->render()->crawler()->filter('input[name="department[code]"]');
        self::assertSame('TALLER_2', $input->attr('value'));
    }

    public function testDepartmentTableSearchesAndHidesInactiveByDefault(): void
    {
        $component = $this->liveComponent('DepartmentTable');
        self::assertCount(3, $component->render()->crawler()->filter('[data-test="department-row"]'));

        $component->set('query', 'tall');
        $rows = $component->render()->crawler()->filter('[data-test="department-row"]');
        self::assertCount(1, $rows);
        self::assertStringContainsString('Taller', $rows->text());

        $component->set('query', '');
        $component->call('toggleActive', ['id' => self::TAL]);
        self::assertInstanceOf(DepartmentDeactivated::class, $this->events()->single(DepartmentDeactivated::class));
        self::assertCount(2, $component->render()->crawler()->filter('[data-test="department-row"]'));

        $component->set('showInactive', true);
        $rows = $component->render()->crawler()->filter('[data-test="department-row"].is-inactive');
        self::assertCount(1, $rows);
        self::assertStringContainsString('Reactivar', $rows->text());
    }
}
