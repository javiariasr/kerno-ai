<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion;

use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Command\UploadDocument;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\Tests\Functional\IdentityAccess\Admin\AdminWebTestCase;
use App\Tests\Support\DocumentIngestion\InMemoryDocumentStorage;
use App\Tests\Support\DocumentIngestion\RecordingDocumentProcessingQueue;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Datos de AdminWebTestCase más Carlos (ROLE_MANAGER, COM), un documento
 * de COM y otro de DIR, ambos ya indexados.
 *
 * El cliente no reinicia el kernel entre peticiones: el almacenamiento y la
 * cola de pruebas viven en memoria y se perderían en cada reinicio.
 */
abstract class DocumentWebTestCase extends AdminWebTestCase
{
    protected const string CARLOS = '019b0a3c-0000-7000-8000-0000000000a3';
    protected const string COM_DOCUMENT = '019b0a3c-0000-7000-8000-0000000000f1';
    protected const string DIR_DOCUMENT = '019b0a3c-0000-7000-8000-0000000000f2';
    protected const string COM_CONTENT = '%PDF-1.7 tarifas comerciales';

    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();

        $this->workDir = sys_get_temp_dir().'/kerno-web-'.bin2hex(random_bytes(6));
        mkdir($this->workDir);

        $this->dispatch(new RegisterUser(self::admin(), self::CARLOS, 'carlos@empresa.es', 'Carlos', 'ROLE_MANAGER', self::PASSWORD, [self::COM]));
        $this->seedDocument(self::CARLOS, self::COM, self::COM_DOCUMENT, 'Tarifas 2027.pdf', self::COM_CONTENT);
        $this->index(self::COM_DOCUMENT);
        $this->seedDocument(self::MARTA, self::DIR, self::DIR_DOCUMENT, 'Plan estratégico.pdf', '%PDF-1.7 plan de dirección');
        $this->index(self::DIR_DOCUMENT);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->workDir.'/*') ?: []);
        @rmdir($this->workDir);
        parent::tearDown();
    }

    protected function seedDocument(string $actorId, string $departmentId, string $documentId, string $fileName, string $content): void
    {
        $provider = self::getContainer()->get(SecurityContextProvider::class);
        \assert($provider instanceof SecurityContextProvider);

        $this->dispatch(new UploadDocument(
            $provider->forUser($actorId),
            $documentId,
            $departmentId,
            $this->tempFile($content),
            $fileName,
            'application/pdf',
        ));
    }

    /**
     * Procesa el último mensaje en cola, como lo haría el worker.
     */
    protected function index(string $documentId): void
    {
        $message = $this->queue()->last();
        self::assertSame($documentId, $message->documentId);
        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new ProcessDocument($message->documentId, $message->requestedBy, $message->generation), [new ReceivedStamp('async_ingestion')]);
    }

    protected function queue(): RecordingDocumentProcessingQueue
    {
        $queue = self::getContainer()->get(RecordingDocumentProcessingQueue::class);
        \assert($queue instanceof RecordingDocumentProcessingQueue);

        return $queue;
    }

    protected function storage(): InMemoryDocumentStorage
    {
        $storage = self::getContainer()->get(InMemoryDocumentStorage::class);
        \assert($storage instanceof InMemoryDocumentStorage);

        return $storage;
    }

    protected function tempFile(string $content): string
    {
        $path = $this->workDir.'/'.bin2hex(random_bytes(6));
        file_put_contents($path, $content);

        return $path;
    }

    protected function copyFixture(string $name): string
    {
        $path = $this->workDir.'/'.bin2hex(random_bytes(6));
        copy(\dirname(__DIR__, 2).'/Fixtures/Docling/source/'.$name, $path);

        return $path;
    }

    protected function documentStatus(string $documentId): string
    {
        $status = $this->connection()->fetchOne('SELECT status FROM documents WHERE id = ?', [$documentId]);
        \assert(\is_string($status));

        return $status;
    }

    protected function logInAs(string $email): void
    {
        $this->logIn($email, self::PASSWORD);
        self::assertResponseRedirects();
    }

    /**
     * Token CSRF real de un formulario de la ficha del documento.
     */
    protected function csrfToken(string $documentId, string $action): string
    {
        $crawler = $this->client->request('GET', '/documents/'.$documentId);
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter(\sprintf('form[action$="/%s"] input[name="_token"]', $action))->attr('value');
    }
}
