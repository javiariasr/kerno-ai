<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\Messenger;

use App\DocumentIngestion\Application\Command\MarkDocumentFailed;
use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbedderUnavailable;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractorUnavailable;
use App\DocumentIngestion\Infrastructure\Messenger\IngestionFailureListener;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

final class IngestionFailureListenerTest extends TestCase
{
    private const string DOCUMENT = '019b2000-0000-7000-8000-0000000000f1';
    private const string USER = '019b2000-0000-7000-8000-0000000000b1';

    /** @var list<object> */
    private array $dispatched = [];

    /** @var list<string> */
    private array $logged = [];

    private bool $busFails = false;

    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function errors(): iterable
    {
        yield 'docling sin respuesta' => [ExtractorUnavailable::unreachable('HTTP 503'), 'service_unavailable'];
        yield 'docling fuera de tiempo' => [ExtractorUnavailable::timedOut(900), 'timeout'];
        yield 'ollama sin respuesta' => [EmbedderUnavailable::unreachable('Connection refused'), 'service_unavailable'];
        yield 'ollama fuera de tiempo' => [EmbedderUnavailable::timedOut(120), 'timeout'];
        yield 'error no previsto' => [new \RuntimeException('SQLSTATE[08006] conexión perdida'), 'service_unavailable'];
    }

    #[DataProvider('errors')]
    public function testLastFailureMarksTheDocumentWithItsReason(\Throwable $error, string $reason): void
    {
        $this->listener()(self::failed(new ProcessDocument(self::DOCUMENT, self::USER, 2), $error));

        self::assertCount(1, $this->dispatched);
        $command = $this->dispatched[0];
        self::assertInstanceOf(MarkDocumentFailed::class, $command);
        self::assertSame(self::DOCUMENT, $command->documentId);
        self::assertSame(self::USER, $command->requestedBy);
        self::assertSame(2, $command->generation);
        self::assertSame($reason, $command->reason);
        self::assertStringContainsString($error->getMessage(), $command->detail);
    }

    public function testNothingWhileRetriesRemain(): void
    {
        $event = self::failed(new ProcessDocument(self::DOCUMENT, self::USER, 1), ExtractorUnavailable::timedOut(900));
        $event->setForRetry();

        $this->listener()($event);

        self::assertSame([], $this->dispatched);
    }

    public function testOtherMessagesAreIgnored(): void
    {
        $this->listener()(self::failed(new \stdClass(), new \RuntimeException('otro')));

        self::assertSame([], $this->dispatched);
    }

    public function testFailureToMarkIsLoggedAndDoesNotStopTheWorker(): void
    {
        $this->busFails = true;

        $this->listener()(self::failed(new ProcessDocument(self::DOCUMENT, self::USER, 1), ExtractorUnavailable::timedOut(900)));

        self::assertCount(1, $this->logged);
        self::assertStringContainsString(self::DOCUMENT, $this->logged[0]);
    }

    private function listener(): IngestionFailureListener
    {
        $bus = new class($this->dispatched, $this->busFails) implements MessageBusInterface {
            /**
             * @param list<object> $dispatched
             */
            public function __construct(private array &$dispatched, private bool $fails)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ($this->fails) {
                    throw new \RuntimeException('base de datos caída');
                }
                $this->dispatched[] = $message;

                return new Envelope($message);
            }
        };
        $logger = new class($this->logged) extends AbstractLogger {
            /**
             * @param list<string> $logged
             */
            public function __construct(private array &$logged)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = strtr((string) $message, ['{document}' => (string) ($context['document'] ?? '')]);
            }
        };
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->createStub(ObjectManager::class));

        return new IngestionFailureListener($bus, $registry, $logger);
    }

    private static function failed(object $message, \Throwable $error): WorkerMessageFailedEvent
    {
        $envelope = new Envelope($message);

        return new WorkerMessageFailedEvent($envelope, 'async_ingestion', new HandlerFailedException($envelope, [$error]));
    }
}
