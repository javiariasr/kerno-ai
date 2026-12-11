<?php

declare(strict_types=1);

namespace App\AuditCompliance\Application;

use App\AuditCompliance\Domain\ActionType;
use App\AuditCompliance\Domain\Actor;
use App\AuditCompliance\Domain\AuditEventId;
use App\AuditCompliance\Domain\AuditLog;
use App\AuditCompliance\Domain\AuditLogRepository;
use App\DocumentIngestion\Application\Event\FolderLinked;
use App\DocumentIngestion\Application\Event\FolderMappingChanged;
use App\DocumentIngestion\Application\Event\FolderMappingSuspended;
use App\DocumentIngestion\Application\Event\FolderUnlinked;
use App\DocumentIngestion\Application\Event\RemoteDocumentContentReplaced;
use App\DocumentIngestion\Application\Event\RemoteDocumentRemoved;
use App\DocumentIngestion\Application\Event\SourceConnectionRegistered;
use App\DocumentIngestion\Application\Event\SourceConnectionVerified;
use App\DocumentIngestion\Application\Event\SourceSyncCompleted;
use App\DocumentIngestion\Application\Event\SourceSyncFailed;
use App\DocumentIngestion\Application\Source\SecretRedactor;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Registros de auditoría de las fuentes remotas (conexiones, vinculaciones de
 * carpetas y sincronizaciones). Como DocumentIngestionAuditor, corre dentro
 * de la transacción que publica el evento.
 *
 * resource_id es la entidad afectada: la conexión, la vinculación, la
 * ejecución de sincronización o el documento. department_id va en los
 * metadatos salvo en las conexiones, que no pertenecen a un departamento.
 *
 * Los eventos no llevan credenciales, pero los textos de error vienen de la
 * API remota: se pasan por SecretRedactor por si alguno arrastra un token o
 * un fragmento de la clave.
 */
final readonly class RemoteSourceAuditor
{
    public function __construct(
        private AuditLogRepository $auditLog,
        private IdGenerator $ids,
    ) {
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onConnectionRegistered(SourceConnectionRegistered $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::SourceConnectionRegistered, $event->connectionId, [
            'provider' => $event->provider,
            'name' => $event->name,
            'principal_email' => $event->principalEmail,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onConnectionVerified(SourceConnectionVerified $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::SourceConnectionVerified, $event->connectionId, [
            'status' => $event->status,
            'error' => self::redact($event->error),
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onFolderLinked(FolderLinked $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::SourceFolderLinked, $event->mappingId, [
            'department_id' => $event->departmentId,
            'connection_id' => $event->connectionId,
            'remote_folder_id' => $event->remoteFolderId,
            'remote_folder_name' => $event->remoteFolderName,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onFolderUnlinked(FolderUnlinked $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::SourceFolderUnlinked, $event->mappingId, [
            'department_id' => $event->departmentId,
            'remote_folder_id' => $event->remoteFolderId,
            'remote_folder_name' => $event->remoteFolderName,
            'removed_document_count' => $event->removedDocumentCount,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onMappingChanged(FolderMappingChanged $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::SourceMappingChanged, $event->mappingId, [
            'department_id' => $event->departmentId,
            'change' => $event->change,
            'status' => $event->status,
            'owner_id' => $event->ownerId,
            'previous_owner_id' => $event->previousOwnerId,
        ]);
    }

    /**
     * La suspensión ocurre porque el propietario ya no puede gestionar el
     * departamento: no hay un contexto válido que copiar, así que el registro
     * es de sistema y owner_id identifica al propietario afectado.
     */
    #[AsMessageHandler(bus: 'event.bus')]
    public function onMappingSuspended(FolderMappingSuspended $event): void
    {
        $this->record($event->occurredAt, Actor::anonymous(), ActionType::SourceMappingSuspended, $event->mappingId, [
            'department_id' => $event->departmentId,
            'owner_id' => $event->ownerId,
            'reason' => $event->reason,
            'sync_run_id' => $event->syncRunId,
            'trigger' => $event->trigger,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onSyncCompleted(SourceSyncCompleted $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::SourceSyncCompleted, $event->syncRunId, [
            'department_id' => $event->departmentId,
            'mapping_id' => $event->mappingId,
            'trigger' => $event->trigger,
            'requested_by' => $event->requestedBy,
            'files_seen' => $event->filesSeen,
            'files_new' => $event->filesNew,
            'files_changed' => $event->filesChanged,
            'files_unchanged' => $event->filesUnchanged,
            'files_removed' => $event->filesRemoved,
            'files_skipped' => $event->filesSkipped,
            'files_duplicate' => $event->filesDuplicate,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onSyncFailed(SourceSyncFailed $event): void
    {
        $this->record($event->occurredAt, self::actorOrSystem($event->actor), ActionType::SourceSyncFailed, $event->syncRunId, [
            'department_id' => $event->departmentId,
            'mapping_id' => $event->mappingId,
            'trigger' => $event->trigger,
            'requested_by' => $event->requestedBy,
            'error' => self::redact($event->error),
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onContentReplaced(RemoteDocumentContentReplaced $event): void
    {
        $this->record($event->occurredAt, self::actor($event->actor), ActionType::DocumentContentReplaced, $event->documentId, [
            'department_id' => $event->departmentId,
            'mapping_id' => $event->mappingId,
            'external_id' => $event->externalId,
            'file_name' => $event->fileName,
            'previous_file_name' => $event->previousFileName,
            'previous_content_hash' => $event->previousContentHash,
            'content_hash' => $event->contentHash,
            'size_bytes' => $event->sizeBytes,
            'generation' => $event->generation,
            'trigger' => $event->trigger,
        ]);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onDocumentRemoved(RemoteDocumentRemoved $event): void
    {
        $this->record($event->occurredAt, self::actorOrSystem($event->actor), ActionType::DocumentRemovedAtSource, $event->documentId, [
            'department_id' => $event->departmentId,
            'mapping_id' => $event->mappingId,
            'external_id' => $event->externalId,
            'file_name' => $event->fileName,
            'previous_status' => $event->previousStatus,
            'deleted_chunk_count' => $event->deletedChunkCount,
            'reason' => $event->reason,
            'trigger' => $event->trigger,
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

    private static function redact(?string $text): ?string
    {
        return null === $text ? null : SecretRedactor::redact($text);
    }

    private static function actor(SecurityContext $context): Actor
    {
        return Actor::user($context->userId, $context->email, $context->departmentIds);
    }

    private static function actorOrSystem(?SecurityContext $context): Actor
    {
        return null === $context ? Actor::anonymous() : self::actor($context);
    }
}
