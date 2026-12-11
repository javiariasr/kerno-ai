<?php

declare(strict_types=1);

namespace App\AuditCompliance\Application;

use App\AuditCompliance\Domain\ActionType;
use App\AuditCompliance\Domain\Actor;
use App\AuditCompliance\Domain\AuditEventId;
use App\AuditCompliance\Domain\AuditLog;
use App\AuditCompliance\Domain\AuditLogRepository;
use App\DocumentIngestion\Application\Event\DocumentDeleted;
use App\DocumentIngestion\Application\Event\DocumentIndexed;
use App\DocumentIngestion\Application\Event\DocumentIngestionFailed;
use App\DocumentIngestion\Application\Event\DocumentReprocessRequested;
use App\DocumentIngestion\Application\Event\DocumentUploaded;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Traduce los eventos públicos de DocumentIngestion a registros de
 * auditoría. Corre de forma síncrona dentro de la transacción que publica el
 * evento (command.bus o TransactionRunner del worker): si no se puede
 * escribir el registro, el cambio de estado del documento tampoco se
 * confirma.
 *
 * resource_id es siempre el id del documento y department_id va en los
 * metadatos de todos los registros, para filtrar la auditoría por
 * departamento.
 */
final readonly class DocumentIngestionAuditor
{
    public function __construct(
        private AuditLogRepository $auditLog,
        private IdGenerator $ids,
    ) {
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onDocumentUploaded(DocumentUploaded $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DocumentUploaded, $event->documentId, [
            'department_id' => $event->departmentId,
            'file_name' => $event->fileName,
            'format' => $event->format,
            'size_bytes' => $event->sizeBytes,
            'source' => $event->source,
            'content_hash' => $event->contentHash,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onDocumentIndexed(DocumentIndexed $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DocumentIndexed, $event->documentId, [
            'department_id' => $event->departmentId,
            'file_name' => $event->fileName,
            'chunk_count' => $event->chunkCount,
            'page_count' => $event->pageCount,
            'embedding_model' => $event->embeddingModel,
            'generation' => $event->generation,
        ]);
    }

    /**
     * Si quien pidió el procesamiento ya no está activo no hay contexto que
     * copiar: el registro queda anónimo y requested_by lo identifica.
     */
    #[AsMessageHandler(bus: 'event.bus')]
    public function onDocumentIngestionFailed(DocumentIngestionFailed $event): void
    {
        $actor = null === $event->actor ? Actor::anonymous() : self::actor($event->actor);
        $this->record($event->occurredAt, $actor, ActionType::DocumentIngestionFailed, $event->documentId, [
            'department_id' => $event->departmentId,
            'file_name' => $event->fileName,
            'requested_by' => $event->requestedBy,
            'failure_reason' => $event->reason,
            'failure_detail' => $event->detail,
            'attempts' => $event->attempts,
            'generation' => $event->generation,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onDocumentReprocessRequested(DocumentReprocessRequested $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DocumentReprocessRequested, $event->documentId, [
            'department_id' => $event->departmentId,
            'file_name' => $event->fileName,
            'previous_status' => $event->previousStatus,
            'new_generation' => $event->generation,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onDocumentDeleted(DocumentDeleted $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DocumentDeleted, $event->documentId, [
            'department_id' => $event->departmentId,
            'file_name' => $event->fileName,
            'previous_status' => $event->previousStatus,
            'deleted_chunk_count' => $event->deletedChunkCount,
        ]);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function record(\DateTimeImmutable $occurredAt, Actor $actor, ActionType $action, string $resourceId, array $metadata): void
    {
        $this->auditLog->append(AuditLog::record(
            new AuditEventId($this->ids->next()),
            $occurredAt,
            $actor,
            $action,
            $resourceId,
            $metadata,
        ));
    }

    private static function actor(SecurityContext $context): Actor
    {
        return Actor::user($context->userId, $context->email, $context->departmentIds);
    }
}
