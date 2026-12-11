<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Domain\Source\TrackedRemoteFileId;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileRepository;
use App\Shared\Application\Transaction\TransactionRunner;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sin esto el archivo se quedaría en pending: el siguiente escaneo no lo
 * reenvía hasta pasada una hora. En import_failed se reintenta en el
 * siguiente escaneo y la interfaz muestra el motivo.
 */
#[AsMessageHandler(bus: 'ingestion.bus')]
final readonly class MarkRemoteImportFailedHandler
{
    public function __construct(
        private TrackedRemoteFileRepository $trackedFiles,
        private TransactionRunner $transactions,
        private Clock $clock,
    ) {
    }

    public function __invoke(MarkRemoteImportFailed $message): void
    {
        $this->transactions->run(function () use ($message): void {
            $tracked = $this->trackedFiles->ofId(new TrackedRemoteFileId($message->trackedFileId));
            // Ya resuelto por otro mensaje, o desvinculado entretanto.
            if (null === $tracked || !$tracked->needsImport()) {
                return;
            }

            $tracked->markImportFailed(SecretRedactor::redact($message->detail), $this->clock->now());
            $this->trackedFiles->save($tracked);
        });
    }
}
