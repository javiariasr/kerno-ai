<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class DocumentControllerTest extends DocumentWebTestCase
{
    public function testDocumentsRequireLogin(): void
    {
        $this->client->request('GET', '/documents');

        self::assertRedirectsToLogin($this->client);
    }

    public function testNavigationLinksToDocuments(): void
    {
        $this->logInAs('ana@empresa.es');

        $crawler = $this->client->request('GET', '/cuenta');
        self::assertResponseIsSuccessful();
        self::assertSame('/documents', $crawler->filter('[data-test=nav-documents]')->attr('href'));

        $crawler = $this->client->request('GET', '/documents');
        self::assertResponseIsSuccessful();
        self::assertSame('page', $crawler->filter('[data-test=nav-documents]')->attr('aria-current'));
    }

    public function testEmployeeListsViewsAndDownloadsOwnDepartmentDocuments(): void
    {
        $this->logInAs('ana@empresa.es');

        $crawler = $this->client->request('GET', '/documents');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-test=document-row]'));
        self::assertStringContainsString('Tarifas 2027.pdf', $crawler->filter('[data-test=document-row]')->text());
        self::assertStringNotContainsString('Plan estratégico', $crawler->filter('main')->text());
        self::assertCount(0, $crawler->filter('[data-test=upload-link]'));

        $crawler = $this->client->request('GET', '/documents/'.self::COM_DOCUMENT);
        self::assertResponseIsSuccessful();
        self::assertSame('Tarifas 2027.pdf', $crawler->filter('[data-test=file-name]')->text());
        self::assertSame(hash('sha256', self::COM_CONTENT), $crawler->filter('[data-test=hash]')->text());
        self::assertCount(0, $crawler->filter('[data-test=reprocess]'));
        self::assertCount(0, $crawler->filter('[data-test=delete]'));

        $this->client->request('GET', '/documents/'.self::COM_DOCUMENT.'/download');
        self::assertResponseIsSuccessful();
        $response = $this->client->getInternalResponse();
        self::assertSame(self::COM_CONTENT, $response->getContent());
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertStringContainsString('attachment; filename=Tarifas_2027.pdf', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testEmployeeCannotUploadReprocessOrDelete(): void
    {
        $this->logInAs('ana@empresa.es');

        $this->client->request('GET', '/documents/upload');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/documents/'.self::COM_DOCUMENT.'/reprocess', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/documents/'.self::COM_DOCUMENT.'/delete', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('indexed', $this->documentStatus(self::COM_DOCUMENT));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignUsers(): iterable
    {
        yield 'empleado de otro departamento' => ['ana@empresa.es'];
        yield 'responsable de otro departamento' => ['carlos@empresa.es'];
        yield 'administrador sin el departamento' => ['admin@empresa.es'];
    }

    #[DataProvider('foreignUsers')]
    public function testForeignDocumentIsNotFoundForEveryAction(string $email): void
    {
        $this->logInAs($email);
        $foreign = 'admin@empresa.es' === $email ? self::COM_DOCUMENT : self::DIR_DOCUMENT;

        $this->client->request('GET', '/documents/'.$foreign);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/documents/'.$foreign.'/download');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/documents/'.$foreign.'/reprocess', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/documents/'.$foreign.'/delete', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);

        self::assertSame('indexed', $this->documentStatus($foreign));
        $crawler = $this->client->request('GET', '/documents');
        self::assertStringNotContainsString($foreign, (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('[data-test=document-row]'));
    }

    public function testUnknownDocumentIsNotFound(): void
    {
        $this->logInAs('carlos@empresa.es');

        $this->client->request('GET', '/documents/019b0a3c-0000-7000-8000-0000000000ff');

        self::assertResponseStatusCodeSame(404);
    }

    public function testManagerUploadsARealPdf(): void
    {
        $this->logInAs('carlos@empresa.es');
        $queued = \count($this->queue()->messages);

        $crawler = $this->client->request('GET', '/documents');
        self::assertCount(1, $crawler->filter('[data-test=upload-link]'));

        $this->submitUpload([$this->uploadedFixture('propuesta-texto.pdf', 'Propuesta cliente.pdf')]);

        self::assertResponseRedirects('/documents', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert', 'Documento subido');
        $row = $crawler->filter('[data-test=document-row]')->reduce(static fn ($r): bool => str_contains($r->text(), 'Propuesta cliente.pdf'));
        self::assertCount(1, $row);
        self::assertSame('pending', $row->attr('data-status'));
        self::assertCount($queued + 1, $this->queue()->messages);

        $id = $this->connection()->fetchOne("SELECT id FROM documents WHERE original_filename = 'Propuesta cliente.pdf'");
        self::assertIsString($id);
        self::assertSame(self::COM, $this->connection()->fetchOne('SELECT department_id FROM documents WHERE id = ?', [$id]));
        $this->client->request('GET', '/documents/'.$id.'/download');
        self::assertSame(
            file_get_contents(\dirname(__DIR__, 2).'/Fixtures/Docling/source/propuesta-texto.pdf'),
            $this->client->getInternalResponse()->getContent(),
        );
    }

    public function testManagerUploadsSeveralFormatsAtOnce(): void
    {
        $this->logInAs('carlos@empresa.es');

        $this->submitUpload([
            $this->uploadedFixture('procedimiento.docx', 'Procedimiento.docx'),
            $this->uploadedFixture('tarifas.xlsx', 'Tarifas.xlsx'),
            $this->uploadedFixture('presentacion.pptx', 'Presentación.pptx'),
        ]);

        self::assertResponseRedirects('/documents', 303);
        self::assertSame(
            ['docx', 'pptx', 'xlsx'],
            $this->connection()->fetchFirstColumn("SELECT format FROM documents WHERE format <> 'pdf' ORDER BY format"),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function spoofedFiles(): iterable
    {
        yield 'texto con extensión .pdf' => ['Presupuesto.pdf', 'Esto no es un PDF, solo texto.'];
        yield 'binario corrupto con extensión .docx' => ['Contrato.docx', random_bytes(2048)];
    }

    #[DataProvider('spoofedFiles')]
    public function testUploadRejectsContentThatIsNotASupportedFormat(string $fileName, string $content): void
    {
        $this->logInAs('carlos@empresa.es');
        $before = $this->connection()->fetchOne('SELECT count(*) FROM documents');

        // El navegador declara un tipo válido: el servidor no se fía de él.
        $this->submitUpload([new UploadedFile($this->tempFile($content), $fileName, 'application/pdf', null, true)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', $fileName.': el contenido no es PDF, DOCX, XLSX ni PPTX');
        self::assertSame($before, $this->connection()->fetchOne('SELECT count(*) FROM documents'));
    }

    public function testDuplicateUploadLinksToExistingDocument(): void
    {
        $this->logInAs('carlos@empresa.es');

        $this->submitUpload([new UploadedFile($this->tempFile(self::COM_CONTENT), 'Copia de tarifas.pdf', null, null, true)]);

        self::assertResponseRedirects('/documents', 303);
        $crawler = $this->client->followRedirect();
        $duplicate = $crawler->filter('[data-test=duplicate]');
        self::assertCount(1, $duplicate);
        self::assertStringContainsString('Copia de tarifas.pdf', $duplicate->text());
        self::assertSame('/documents/'.self::COM_DOCUMENT, $duplicate->filter('a')->attr('href'));
        self::assertSame('1', (string) $this->connection()->fetchOne("SELECT count(*) FROM documents WHERE department_id = ?", [self::COM]));
    }

    public function testUploadDepartmentChoicesAreTheUsersOwn(): void
    {
        $this->dispatch(new \App\IdentityAccess\Application\User\Command\RegisterUser(self::admin(), '019b0a3c-0000-7000-8000-0000000000a4', 'lucia@empresa.es', 'Lucía', 'ROLE_MANAGER', self::PASSWORD, [self::COM, self::TAL]));
        $this->logInAs('lucia@empresa.es');

        $crawler = $this->client->request('GET', '/documents/upload');

        self::assertResponseIsSuccessful();
        $options = $crawler->filter('select[name="document_upload[departmentId]"] option')->each(static fn ($o): string => (string) $o->attr('value'));
        self::assertEqualsCanonicalizing([self::COM, self::TAL], array_values(array_filter($options)));
    }

    public function testUploadToForeignDepartmentIsRejected(): void
    {
        $this->logInAs('carlos@empresa.es');
        $crawler = $this->client->request('GET', '/documents/upload');
        $token = (string) $crawler->filter('input[name="document_upload[_token]"]')->attr('value');

        $this->client->request(
            'POST',
            '/documents/upload',
            ['document_upload' => ['departmentId' => self::DIR, '_token' => $token]],
            ['document_upload' => ['files' => [$this->uploadedFixture('propuesta-texto.pdf', 'Fuera.pdf')]]],
        );

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT count(*) FROM documents WHERE original_filename = 'Fuera.pdf'"));
    }

    public function testManagerReprocessesAndDeletesOwnDepartmentDocument(): void
    {
        $this->logInAs('carlos@empresa.es');
        $queued = \count($this->queue()->messages);

        $token = $this->csrfToken(self::COM_DOCUMENT, 'reprocess');
        $this->client->request('POST', '/documents/'.self::COM_DOCUMENT.'/reprocess', ['_token' => $token]);
        self::assertResponseRedirects('/documents/'.self::COM_DOCUMENT, 303);
        self::assertSame('pending', $this->documentStatus(self::COM_DOCUMENT));
        self::assertCount($queued + 1, $this->queue()->messages);

        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('[data-test=progress]'));
        self::assertCount(0, $crawler->filter('[data-test=reprocess]'));

        $token = (string) $crawler->filter('form[action$="/delete"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/documents/'.self::COM_DOCUMENT.'/delete', ['_token' => $token]);
        self::assertResponseRedirects('/documents', 303);
        self::assertSame('deleted', $this->documentStatus(self::COM_DOCUMENT));

        $this->client->request('GET', '/documents/'.self::COM_DOCUMENT);
        self::assertResponseStatusCodeSame(404);
    }

    public function testReprocessAndDeleteRequireAValidCsrfToken(): void
    {
        $this->logInAs('carlos@empresa.es');

        $this->client->request('POST', '/documents/'.self::COM_DOCUMENT.'/reprocess', ['_token' => 'no-valido']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/documents/'.self::COM_DOCUMENT.'/delete');
        self::assertResponseStatusCodeSame(403);

        self::assertSame('indexed', $this->documentStatus(self::COM_DOCUMENT));
    }

    /**
     * @param list<UploadedFile> $files
     */
    private function submitUpload(array $files): void
    {
        $crawler = $this->client->request('GET', '/documents/upload');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="document_upload[_token]"]')->attr('value');

        $this->client->request(
            'POST',
            '/documents/upload',
            ['document_upload' => ['departmentId' => self::COM, '_token' => $token]],
            ['document_upload' => ['files' => $files]],
        );
    }

    private function uploadedFixture(string $fixture, string $clientName): UploadedFile
    {
        return new UploadedFile($this->copyFixture($fixture), $clientName, null, null, true);
    }
}
