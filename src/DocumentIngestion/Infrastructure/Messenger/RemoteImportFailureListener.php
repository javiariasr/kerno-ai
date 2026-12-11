<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Messenger;

use App\DocumentIngestion\Application\Source\ImportRemoteFile;
use App\DocumentIngestion\Application\Source\MarkRemoteImportFailed;
use App\DocumentIngestion\Application\Source\SecretRedactor;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Cuando un ImportRemoteFile agota los reintentos (red o cuota de Drive
 * durante más de una hora), el archivo seguido pasa a import_failed con el
 * último error saneado (SecretRedactor). El mensaje pasa además al
 * transporte failed.
 */
#[AsEventListener]
final readonly class RemoteImportFailureListener
{
    public function __construct(
        #[Autowire(service: 'ingestion.bus')]
        private MessageBusInterface $bus,
        private ManagerRegistry $doctrine,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $message = $envelope->getMessage();
        if ($event->willRetry() || !$message instanceof ImportRemoteFile) {
            return;
        }

        $retries = $envelope->last(RedeliveryStamp::class)?->getRetryCount() ?? 0;
        $detail = \sprintf(
            'La importación falló tras %d reintentos: %s',
            $retries,
            SecretRedactor::redact(self::cause($event->getThrowable())->getMessage()),
        );

        try {
            // Si el error vino de un flush, Doctrine cerró el EntityManager.
            $manager = $this->doctrine->getManager();
            if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
                $this->doctrine->resetManager();
            }

            $this->bus->dispatch(new MarkRemoteImportFailed($message->trackedFileId, $detail));
        } catch (\Throwable $e) {
            $this->logger->error('No se pudo marcar como fallida la importación del archivo seguido {tracked}: {error}', [
                'tracked' => $message->trackedFileId,
                'error' => SecretRedactor::redact($e->getMessage()),
            ]);
        }
    }

    private static function cause(\Throwable $error): \Throwable
    {
        while ($error instanceof WrappedExceptionsInterface) {
            $wrapped = $error->getWrappedExceptions(recursive: true);
            $first = reset($wrapped);
            if (false === $first) {
                break;
            }
            $error = $first;
        }

        return $error;
    }
}
