<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Source\ImportRemoteFile;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Un ImportRemoteFile que agota los reintentos deja el archivo en
 * import_failed con el error saneado, en lugar de pendiente.
 */
final class RemoteImportFailureListenerTest extends SourceApplicationTestCase
{
    public function testExhaustedRetriesMarkTheFileAsFailedWithoutSecrets(): void
    {
        $message = $this->pendingImport();
        $error = RemoteSourceUnavailable::because('HTTP 503 con Authorization: Bearer ya29.secreto-del-token y {"private_key":"-----BEGIN PRIVATE KEY-----abc"}');
        $log = self::logFile();
        clearstatcache();
        $offset = is_file($log) ? (int) filesize($log) : 0;

        $this->fail_($message, $error, willRetry: false, retries: 5);

        // Messenger registra el fallo definitivo (CRITICAL) con el mensaje de
        // la excepción: SecretRedactingProcessor lo sanea antes de escribirlo.
        $written = (string) file_get_contents($log, offset: $offset);
        self::assertStringContainsString('ImportRemoteFile', $written);
        self::assertStringNotContainsString('ya29.secreto-del-token', $written);
        self::assertStringNotContainsString('BEGIN PRIVATE KEY', $written);

        self::assertSame('import_failed', $this->trackedStatus('1Oferta'));
        $detail = (string) ($this->tracked('1Oferta')['detail'] ?? '');
        self::assertStringContainsString('tras 5 reintentos', $detail);
        self::assertStringContainsString('HTTP 503', $detail);
        self::assertStringNotContainsString('ya29.secreto-del-token', $detail);
        self::assertStringNotContainsString('BEGIN PRIVATE KEY', $detail);
    }

    public function testAFailureThatWillBeRetriedChangesNothing(): void
    {
        $message = $this->pendingImport();

        $this->fail_($message, RemoteSourceUnavailable::because('HTTP 503'), willRetry: true, retries: 1);

        self::assertSame('pending', $this->trackedStatus('1Oferta'));
    }

    public function testAFileResolvedMeanwhileIsNotTouched(): void
    {
        $message = $this->pendingImport();
        $this->runPendingImports();

        $this->fail_($message, RemoteSourceUnavailable::because('HTTP 503'), willRetry: false, retries: 5);

        self::assertSame('tracked', $this->trackedStatus('1Oferta'));
    }

    private static function logFile(): string
    {
        $kernel = self::$kernel ?? throw new \LogicException('Kernel no arrancado.');

        return $kernel->getLogDir().'/'.$kernel->getEnvironment().'.log';
    }

    private function pendingImport(): ImportRemoteFile
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->requestSync();
        $this->runPendingSyncs();
        self::assertSame('pending', $this->trackedStatus('1Oferta'));

        return $this->syncQueue->imports[0];
    }

    private function fail_(ImportRemoteFile $message, \Throwable $error, bool $willRetry, int $retries): void
    {
        $envelope = new Envelope($message, [new RedeliveryStamp($retries)]);
        $event = new WorkerMessageFailedEvent($envelope, 'async_source_import', new HandlerFailedException($envelope, [$error]));
        if ($willRetry) {
            $event->setForRetry();
        }

        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        \assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->dispatch($event);
    }
}
