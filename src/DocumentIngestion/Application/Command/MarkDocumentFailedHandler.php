<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\DocumentIngestion\Application\Event\DocumentIngestionFailed;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Document\FailureReason;
use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Application\Transaction\TransactionRunner;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Solo cierra la generación indicada y si sigue en curso: si mientras
 * tanto se borró, se reprocesó o terminó, no hay nada que marcar.
 */
#[AsMessageHandler(bus: 'ingestion.bus')]
final readonly class MarkDocumentFailedHandler
{
    public function __construct(
        private DocumentRepository $documents,
        private SecurityContextProvider $securityContexts,
        private TransactionRunner $transactions,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    public function __invoke(MarkDocumentFailed $command): void
    {
        $reason = FailureReason::from($command->reason);

        $this->transactions->run(function () use ($command, $reason): void {
            $document = $this->documents->ofId(new DocumentId($command->documentId));
            if (null === $document || !$document->isGeneration($command->generation) || !$document->status()->isInProgress()) {
                return;
            }

            $now = $this->clock->now();
            $document->fail($reason, $command->detail, $now);
            $this->documents->save($document);

            $this->events->publish(new DocumentIngestionFailed(
                $this->requester($command->requestedBy),
                $command->requestedBy,
                $document->id()->value,
                $document->departmentId()->value,
                $document->fileName()->value,
                $document->generation(),
                $document->attempts(),
                $reason->value,
                $document->failureDetail(),
                $now,
            ));
        });
    }

    private function requester(string $userId): ?SecurityContext
    {
        try {
            return $this->securityContexts->forUser($userId);
        } catch (NotAuthenticated) {
            return null;
        }
    }
}
