<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Scheduler;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Scheduler\Event\PostRunEvent;

/**
 * Registra el latido tras cada tick de document_sync que el scheduler llega
 * a enviar a su cola. Lo leen SchedulerHealthCheck y kerno:documents:sync
 * --status.
 */
#[AsEventListener]
final readonly class SchedulerHeartbeatListener
{
    public function __construct(
        private SchedulerHeartbeat $heartbeat,
        private ClockInterface $clock,
        // No se inyecta DocumentSyncSchedule: con stateful, el contenedor lo
        // sustituye por el Schedule que devuelve.
        #[Autowire(env: 'int:DRIVE_SYNC_INTERVAL')]
        private int $intervalSeconds,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PostRunEvent $event): void
    {
        if (DocumentSyncSchedule::NAME !== $event->getMessageContext()->name) {
            return;
        }

        try {
            $this->heartbeat->record(DocumentSyncSchedule::NAME, $this->clock->now(), $this->intervalSeconds);
        } catch (\Throwable $e) {
            // Sin latido, /health avisará; el tick ya se envió.
            $this->logger->warning('No se pudo registrar el latido del scheduler: {error}', ['error' => $e->getMessage()]);
        }
    }
}
