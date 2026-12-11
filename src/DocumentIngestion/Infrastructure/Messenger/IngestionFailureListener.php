<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Messenger;

use App\DocumentIngestion\Application\Command\MarkDocumentFailed;
use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Domain\Document\FailureReason;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbedderUnavailable;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbeddingFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractorUnavailable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Cuando un ProcessDocument agota los reintentos, el documento se quedaría
 * en extracting o embedding para siempre: se marca como failed con el
 * motivo del último error. El mensaje pasa además al transporte failed.
 */
#[AsEventListener]
final readonly class IngestionFailureListener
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
        $message = $event->getEnvelope()->getMessage();
        if ($event->willRetry() || !$message instanceof ProcessDocument) {
            return;
        }

        $error = self::cause($event->getThrowable());
        [$reason, $detail] = self::reasonFor($error);

        try {
            // Si el error vino de un flush, Doctrine cerró el EntityManager y
            // MarkDocumentFailed no podría guardar nada con él.
            $manager = $this->doctrine->getManager();
            if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
                $this->doctrine->resetManager();
            }

            $this->bus->dispatch(new MarkDocumentFailed(
                $message->documentId,
                $message->requestedBy,
                $message->generation,
                $reason->value,
                $detail,
            ));
        } catch (\Throwable $e) {
            // El worker sigue con los demás documentos; este queda en curso y
            // el mensaje está en el transporte failed para reintentarlo a mano.
            $this->logger->error('No se pudo marcar como fallido el documento {document}: {error}', [
                'document' => $message->documentId,
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * @return array{FailureReason, string}
     */
    public static function reasonFor(\Throwable $error): array
    {
        $reason = match (true) {
            $error instanceof ExtractorUnavailable, $error instanceof EmbedderUnavailable,
            $error instanceof ExtractionFailed, $error instanceof EmbeddingFailed => $error->reason,
            // Un error no previsto (base de datos, código): el documento no
            // se pudo procesar por causas ajenas al archivo.
            default => FailureReason::ServiceUnavailable,
        };

        return [$reason, \sprintf('%s (agotados los reintentos)', $error->getMessage())];
    }

    /**
     * La excepción del handler, sin el HandlerFailedException de Messenger.
     */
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
