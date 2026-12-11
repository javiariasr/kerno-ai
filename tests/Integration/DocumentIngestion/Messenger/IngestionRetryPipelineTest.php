<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Messenger;

use App\DocumentIngestion\Application\Command\DeleteDocument;
use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Command\ReprocessDocument;
use App\DocumentIngestion\Application\Event\DocumentIndexed;
use App\DocumentIngestion\Application\Event\DocumentIngestionFailed;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbedderUnavailable;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractorUnavailable;
use App\DocumentIngestion\Infrastructure\Messenger\MessengerDocumentProcessingQueue;
use App\Tests\Integration\DocumentIngestion\Application\DocumentApplicationTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * El pipeline completo de Messenger: ProcessDocument va por ingestion.bus al
 * transporte async_ingestion (en memoria en test) y lo consume el comando
 * messenger:consume real, con la estrategia de reintentos y los listeners
 * de fallo configurados. El reloj fijado decide cuándo vence cada retraso.
 */
final class IngestionRetryPipelineTest extends DocumentApplicationTestCase
{
    private InMemoryTransport $transport;
    private InMemoryTransport $failed;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $transport = $container->get('messenger.transport.async_ingestion');
        $failed = $container->get('messenger.transport.failed');
        \assert($transport instanceof InMemoryTransport && $failed instanceof InMemoryTransport);
        $this->transport = $transport;
        $this->failed = $failed;
    }

    public function testUploadQueueSendsProcessDocumentToTheIngestionTransport(): void
    {
        $this->uploadAndQueue();

        $envelopes = $this->transport->all();
        self::assertCount(1, $envelopes);
        self::assertEquals(new ProcessDocument(self::DOCUMENT, self::COMMERCIAL_MANAGER, 1), $envelopes[0]->getMessage());
        self::assertSame(0, $this->extractor->calls, 'El procesamiento no ocurre al subir sino en el worker.');
    }

    public function testTransientFailuresAreRetriedWithBackoffUntilTheDocumentIsIndexed(): void
    {
        $this->uploadAndQueue();
        $this->extractor->failWith(ExtractorUnavailable::unreachable('HTTP 503'));
        $this->embedder->failWith(EmbedderUnavailable::unreachable('Connection refused'));

        // 1.º intento: Docling no responde.
        $this->consumeOne();
        self::assertSame(DocumentStatus::Extracting, $this->view()->status);
        $this->assertNextRetry(1, 30);

        // 2.º intento: extrae, pero Ollama no responde.
        $this->advanceUntilAvailable();
        $this->consumeOne();
        self::assertSame(DocumentStatus::Embedding, $this->view()->status);
        $this->assertNextRetry(2, 120);

        // 3.º intento: reutiliza la extracción y termina.
        $this->advanceUntilAvailable();
        $this->consumeOne();

        $view = $this->view();
        self::assertSame(DocumentStatus::Indexed, $view->status);
        self::assertSame(3, $view->attempts);
        self::assertSame(2, $this->extractor->calls);
        self::assertSame(2, $this->embedder->calls);
        self::assertSame(2, $this->chunkCount());
        self::assertSame(0, $this->transport->getMessageCount());
        self::assertSame(0, $this->failed->getMessageCount());
        self::assertCount(1, $this->events->ofType(DocumentIndexed::class));
        self::assertSame([], $this->events->ofType(DocumentIngestionFailed::class));
    }

    public function testExhaustedRetriesMarkTheDocumentFailed(): void
    {
        $this->uploadAndQueue();
        $timeout = ExtractorUnavailable::timedOut(900);
        $this->extractor->failWith($timeout, $timeout, $timeout, $timeout);

        $this->consumeOne();
        $this->assertNextRetry(1, 30);
        $this->advanceUntilAvailable();
        $this->consumeOne();
        $this->assertNextRetry(2, 120);
        $this->advanceUntilAvailable();
        $this->consumeOne();
        $this->assertNextRetry(3, 480);
        self::assertSame([], $this->events->ofType(DocumentIngestionFailed::class), 'Mientras quedan reintentos el documento sigue en curso.');

        $this->advanceUntilAvailable();
        $this->consumeOne();

        self::assertSame(4, $this->extractor->calls);
        self::assertSame(0, $this->transport->getMessageCount());
        self::assertSame(1, $this->failed->getMessageCount(), 'El mensaje queda en el transporte failed.');

        $view = $this->view();
        self::assertSame(DocumentStatus::Failed, $view->status);
        self::assertSame('timeout', $view->failureReason);
        self::assertStringContainsString('agotados los reintentos', (string) $view->failureDetail);

        $event = $this->events->single(DocumentIngestionFailed::class);
        self::assertSame('timeout', $event->reason);
        self::assertSame(self::DOCUMENT, $event->documentId);
        self::assertSame(self::COMMERCIAL_MANAGER, $event->actor?->userId);
    }

    public function testExhaustedRetriesOfOllamaAreServiceUnavailable(): void
    {
        $this->uploadAndQueue();
        $down = EmbedderUnavailable::unreachable('Connection refused');
        $this->embedder->failWith($down, $down, $down, $down);

        $this->consumeOne();
        for ($retry = 1; $retry <= 3; ++$retry) {
            $this->advanceUntilAvailable();
            $this->consumeOne();
        }

        self::assertSame('service_unavailable', $this->view()->failureReason);
        self::assertSame(1, $this->extractor->calls, 'Ningún reintento repite la extracción.');
        self::assertSame('service_unavailable', $this->events->single(DocumentIngestionFailed::class)->reason);
    }

    public function testPermanentFailureIsNotRetried(): void
    {
        $this->uploadAndQueue();
        $this->extractor->failWith(ExtractionFailed::rejected('HTTP 422: archivo cifrado'));

        $this->consumeOne();

        self::assertSame('extraction_failed', $this->view()->failureReason);
        self::assertSame(0, $this->transport->getMessageCount());
        self::assertSame(0, $this->failed->getMessageCount());
        self::assertCount(1, $this->events->ofType(DocumentIngestionFailed::class));
    }

    public function testStaleGenerationIsAcknowledgedWithoutWork(): void
    {
        $this->uploadAndQueue();
        $this->consumeOne();
        self::assertSame(DocumentStatus::Indexed, $this->view()->status);

        $this->dispatch(new ReprocessDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));
        // Llega tarde un mensaje de la generación 1.
        $this->queue()->enqueue(new ProcessDocument(self::DOCUMENT, self::COMMERCIAL_MANAGER, 1));

        $this->consumeOne();

        self::assertSame(DocumentStatus::Pending, $this->view()->status);
        self::assertSame(1, $this->extractor->calls);
        self::assertSame(0, $this->transport->getMessageCount());
        self::assertSame(0, $this->failed->getMessageCount());
    }

    public function testMessageForADeletedDocumentIsAcknowledgedWithoutWork(): void
    {
        $this->uploadAndQueue();
        $this->dispatch(new DeleteDocument($this->contextOf(self::COMMERCIAL_MANAGER), self::DOCUMENT));
        $this->events->clear();

        $this->consumeOne();

        self::assertSame(0, $this->extractor->calls);
        self::assertSame(0, $this->transport->getMessageCount());
        self::assertSame(0, $this->failed->getMessageCount());
        self::assertSame([], $this->events->all());
    }

    private function uploadAndQueue(): void
    {
        $this->upload();
        // En test la subida usa una cola que solo graba: aquí el mensaje va
        // por el adaptador real.
        $this->queue()->enqueue($this->queue->last());
    }

    private function queue(): MessengerDocumentProcessingQueue
    {
        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);

        return new MessengerDocumentProcessingQueue($bus);
    }

    /**
     * Un mensaje con messenger:consume. --no-reset: reiniciar los servicios
     * vaciaría el transporte en memoria entre mensajes.
     */
    private function consumeOne(): void
    {
        self::assertNotEmpty($this->transport->get(), 'No hay ningún mensaje disponible para consumir.');

        $application = new Application(self::$kernel ?? throw new \LogicException('Kernel sin arrancar.'));
        $tester = new CommandTester($application->find('messenger:consume'));
        $tester->execute([
            'receivers' => ['async_ingestion'],
            '--bus' => 'ingestion.bus',
            '--limit' => '1',
            '--time-limit' => '10',
            '--no-reset' => null,
        ]);
        $tester->assertCommandIsSuccessful();
    }

    /**
     * El reintento está en cola con el retraso esperado (más el 10 % de
     * variación aleatoria) y todavía no se puede consumir.
     */
    private function assertNextRetry(int $retryCount, int $seconds): void
    {
        $envelopes = $this->transport->all();
        self::assertCount(1, $envelopes);
        self::assertSame($retryCount, $envelopes[0]->last(RedeliveryStamp::class)?->getRetryCount());

        $delay = $envelopes[0]->last(DelayStamp::class)?->getDelay();
        self::assertNotNull($delay);
        self::assertGreaterThanOrEqual($seconds * 900, $delay);
        self::assertLessThanOrEqual($seconds * 1100, $delay);

        self::assertSame([], $this->transport->get(), 'El reintento no debe estar disponible antes de su retraso.');
    }

    private function advanceUntilAvailable(): void
    {
        $delay = $this->transport->all()[0]->last(DelayStamp::class)?->getDelay() ?? 0;
        $clock = Clock::get();
        \assert($clock instanceof MockClock);
        $clock->sleep($delay / 1000 + 1);
    }
}
