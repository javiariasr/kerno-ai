<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application;

use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Command\UploadDocument;
use App\DocumentIngestion\Application\Query\DocumentView;
use App\DocumentIngestion\Application\Query\GetDocument;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\Tests\Integration\IdentityAccess\Application\ApplicationTestCase;
use App\Tests\Support\DocumentIngestion\FakeDocumentExtractor;
use App\Tests\Support\DocumentIngestion\FakeEmbeddingGenerator;
use App\Tests\Support\DocumentIngestion\InMemoryDocumentStorage;
use App\Tests\Support\DocumentIngestion\RecordingDocumentProcessingQueue;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Casos de uso de DocumentIngestion a través de los buses reales, con
 * dobles deterministas de Docling, Ollama, el almacenamiento y la cola.
 *
 * Dos departamentos: comercial y técnico. Una responsable (ROLE_MANAGER) y
 * un empleado (ROLE_USER) en comercial, y un responsable en técnico.
 */
abstract class DocumentApplicationTestCase extends ApplicationTestCase
{
    protected const string COMMERCIAL = '019b2000-0000-7000-8000-0000000000d1';
    protected const string TECHNICAL = '019b2000-0000-7000-8000-0000000000d2';
    protected const string COMMERCIAL_MANAGER = '019b2000-0000-7000-8000-0000000000b1';
    protected const string COMMERCIAL_EMPLOYEE = '019b2000-0000-7000-8000-0000000000b2';
    protected const string TECHNICAL_MANAGER = '019b2000-0000-7000-8000-0000000000b3';
    protected const string DOCUMENT = '019b2000-0000-7000-8000-0000000000f1';

    protected FakeDocumentExtractor $extractor;
    protected FakeEmbeddingGenerator $embedder;
    protected InMemoryDocumentStorage $storage;
    protected RecordingDocumentProcessingQueue $queue;

    private MessageBusInterface $ingestionBus;
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $extractor = $container->get(FakeDocumentExtractor::class);
        $embedder = $container->get(FakeEmbeddingGenerator::class);
        $storage = $container->get(InMemoryDocumentStorage::class);
        $queue = $container->get(RecordingDocumentProcessingQueue::class);
        $ingestionBus = $container->get('ingestion.bus');
        \assert($extractor instanceof FakeDocumentExtractor && $embedder instanceof FakeEmbeddingGenerator);
        \assert($storage instanceof InMemoryDocumentStorage && $queue instanceof RecordingDocumentProcessingQueue);
        \assert($ingestionBus instanceof MessageBusInterface);
        $this->extractor = $extractor;
        $this->embedder = $embedder;
        $this->storage = $storage;
        $this->queue = $queue;
        $this->ingestionBus = $ingestionBus;

        $this->workDir = sys_get_temp_dir().'/kerno-upload-'.bin2hex(random_bytes(6));
        mkdir($this->workDir);

        $this->createDepartment(self::COMMERCIAL, 'COMERCIAL', 'Comercial');
        $this->createDepartment(self::TECHNICAL, 'TECNICO', 'Técnico');
        $this->registerUser(self::COMMERCIAL_MANAGER, 'jefa.comercial@empresa.es', [self::COMMERCIAL], 'ROLE_MANAGER');
        $this->registerUser(self::COMMERCIAL_EMPLOYEE, 'empleado.comercial@empresa.es', [self::COMMERCIAL]);
        $this->registerUser(self::TECHNICAL_MANAGER, 'jefe.tecnico@empresa.es', [self::TECHNICAL], 'ROLE_MANAGER');
        $this->events->clear();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->workDir.'/*') ?: []);
        @rmdir($this->workDir);
        parent::tearDown();
    }

    protected function contextOf(string $userId): SecurityContext
    {
        $provider = self::getContainer()->get(SecurityContextProvider::class);
        \assert($provider instanceof SecurityContextProvider);

        return $provider->forUser($userId);
    }

    protected function upload(
        string $content = '%PDF-1.7 propuesta comercial',
        string $actorId = self::COMMERCIAL_MANAGER,
        string $departmentId = self::COMMERCIAL,
        string $documentId = self::DOCUMENT,
        string $mimeType = 'application/pdf',
        string $fileName = 'Propuesta 2027.pdf',
    ): void {
        $this->dispatch(new UploadDocument(
            $this->contextOf($actorId),
            $documentId,
            $departmentId,
            $this->uploadedFile($content),
            $fileName,
            $mimeType,
        ));
    }

    protected function uploadedFile(string $content): string
    {
        $path = $this->workDir.'/'.bin2hex(random_bytes(6));
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * Como lo entrega el worker: ReceivedStamp hace que ingestion.bus lo
     * maneje aquí en lugar de enviarlo otra vez a async_ingestion. El
     * pipeline real de Messenger se prueba en IngestionRetryPipelineTest.
     * Un mensaje recibido no pasa por unwrap_exceptions: se relanza aquí la
     * excepción del handler, que es la que vería el worker.
     */
    protected function process(ProcessDocument $message): void
    {
        try {
            $this->ingestionBus->dispatch($message, [new ReceivedStamp('async_ingestion')]);
        } catch (HandlerFailedException $e) {
            throw $e->getWrappedExceptions()[array_key_first($e->getWrappedExceptions())] ?? $e;
        }
    }

    /**
     * Sube el documento y procesa el mensaje que deja en cola.
     */
    protected function uploadAndIndex(): void
    {
        $this->upload();
        $this->process($this->queue->last());
    }

    protected function view(string $documentId = self::DOCUMENT, string $actorId = self::COMMERCIAL_MANAGER): DocumentView
    {
        return $this->ask(new GetDocument($this->contextOf($actorId), $documentId));
    }

    protected function chunkCount(string $documentId = self::DOCUMENT): int
    {
        $count = $this->connection->fetchOne('SELECT count(*) FROM document_chunks WHERE document_id = ?', [$documentId]);
        \assert(is_numeric($count));

        return (int) $count;
    }

    protected static function originalKey(string $documentId = self::DOCUMENT, string $departmentId = self::COMMERCIAL): StorageKey
    {
        return StorageKey::forOriginal(new OwningDepartmentId($departmentId), new DocumentId($documentId), DocumentFormat::Pdf);
    }

    protected static function extractionKey(string $documentId = self::DOCUMENT, string $departmentId = self::COMMERCIAL): StorageKey
    {
        return StorageKey::forArtifact(new OwningDepartmentId($departmentId), new DocumentId($documentId), 'extraction.json');
    }
}
