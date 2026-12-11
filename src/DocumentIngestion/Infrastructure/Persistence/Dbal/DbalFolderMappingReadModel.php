<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Dbal;

use App\DocumentIngestion\Application\Query\Source\FolderMappingReadModel;
use App\DocumentIngestion\Application\Query\Source\FolderMappingView;
use App\DocumentIngestion\Application\Query\Source\SyncRunView;
use App\DocumentIngestion\Application\Query\Source\TrackedFileCounts;
use App\DocumentIngestion\Application\Query\Source\TrackedFilePage;
use App\DocumentIngestion\Application\Query\Source\TrackedFileView;
use App\DocumentIngestion\Domain\Source\MappingStatus;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Domain\Source\SuspensionReason;
use App\DocumentIngestion\Domain\Source\SyncCounters;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Infrastructure\Persistence\Dbal\DbalRow;
use Doctrine\DBAL\Connection;

/**
 * Como DbalDocumentReadModel, el aislamiento departamental va siempre en el
 * WHERE (m.department_id = ANY(:authorized_department_ids)): las
 * ejecuciones y los archivos rastreados se leen a través de su vinculación,
 * así que tampoco sale nada de otro departamento.
 */
final readonly class DbalFolderMappingReadModel implements FolderMappingReadModel
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
    private const int MAX_PER_PAGE = 200;

    private const string RUN_COLUMNS = <<<'SQL'
        r.id AS run_id, r.mapping_id AS run_mapping_id, r.trigger_type AS run_trigger, r.requested_by AS run_requested_by,
        rq.full_name AS run_requester_name, r.status AS run_status, r.files_seen AS run_files_seen, r.files_new AS run_files_new,
        r.files_changed AS run_files_changed, r.files_unchanged AS run_files_unchanged, r.files_removed AS run_files_removed,
        r.files_skipped AS run_files_skipped, r.files_duplicate AS run_files_duplicate, r.error AS run_error,
        r.queued_at AS run_queued_at, r.started_at AS run_started_at, r.finished_at AS run_finished_at
        SQL;

    private const string SELECT_MAPPINGS = <<<'SQL'
        SELECT m.id, m.connection_id, c.name AS connection_name, c.provider, c.principal_email,
               m.remote_folder_id, m.remote_folder_name, m.remote_drive_id,
               m.department_id, dep.code AS department_code, dep.name AS department_name,
               m.linked_by, lb.full_name AS linked_by_name, m.owner_id, ow.full_name AS owner_name,
               m.status, m.suspension_reason, m.last_synced_at, m.last_sync_status, m.created_at,
               f.pending, f.tracked, f.duplicate, f.skipped, f.failed,
               %s
        FROM folder_department_mappings m
        JOIN source_connections c ON c.id = m.connection_id
        JOIN departments dep ON dep.id = m.department_id
        JOIN users lb ON lb.id = m.linked_by
        JOIN users ow ON ow.id = m.owner_id
        LEFT JOIN LATERAL (
            SELECT * FROM source_sync_runs WHERE mapping_id = m.id ORDER BY queued_at DESC, id DESC LIMIT 1
        ) r ON true
        LEFT JOIN users rq ON rq.id = r.requested_by
        CROSS JOIN LATERAL (
            SELECT count(*) FILTER (WHERE t.status = 'pending') AS pending,
                   count(*) FILTER (WHERE t.status = 'tracked') AS tracked,
                   count(*) FILTER (WHERE t.status = 'duplicate') AS duplicate,
                   count(*) FILTER (WHERE t.status IN ('skipped_unsupported', 'skipped_too_large', 'skipped_export_too_large')) AS skipped,
                   count(*) FILTER (WHERE t.status = 'import_failed') AS failed
            FROM tracked_remote_files t WHERE t.mapping_id = m.id
        ) f
        SQL;

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function list(SecurityContext $context): array
    {
        if (!$context->hasAuthorizedDepartments()) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            \sprintf(self::SELECT_MAPPINGS, self::RUN_COLUMNS).' WHERE m.department_id = ANY(CAST(:authorized_department_ids AS uuid[])) ORDER BY dep.name, m.remote_folder_name, m.id',
            ['authorized_department_ids' => self::departmentArray($context)],
        );

        return array_map(self::toMappingView(...), $rows);
    }

    /**
     * Todas las vinculaciones, sin filtrar por departamento, solo para
     * kerno:documents:sync --status (operación del servidor). Son metadatos
     * de la sincronización: nunca contenido de documentos ni fragmentos.
     * No forma parte de FolderMappingReadModel para que ningún caso de uso
     * con un usuario lo pueda usar.
     *
     * @return list<FolderMappingView>
     */
    public function listAllForOperators(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(self::SELECT_MAPPINGS, self::RUN_COLUMNS).' ORDER BY dep.name, m.remote_folder_name, m.id',
        );

        return array_map(self::toMappingView(...), $rows);
    }

    public function byId(SecurityContext $context, string $mappingId): ?FolderMappingView
    {
        $mappingId = strtolower($mappingId);
        if (!$context->hasAuthorizedDepartments() || 1 !== preg_match(self::UUID_PATTERN, $mappingId)) {
            return null;
        }

        $row = $this->connection->fetchAssociative(
            \sprintf(self::SELECT_MAPPINGS, self::RUN_COLUMNS).' WHERE m.id = :id AND m.department_id = ANY(CAST(:authorized_department_ids AS uuid[]))',
            ['id' => $mappingId, 'authorized_department_ids' => self::departmentArray($context)],
        );

        return false === $row ? null : self::toMappingView($row);
    }

    public function runs(SecurityContext $context, string $mappingId, int $limit = 20): array
    {
        $mappingId = strtolower($mappingId);
        if (!$context->hasAuthorizedDepartments() || 1 !== preg_match(self::UUID_PATTERN, $mappingId)) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT %s FROM source_sync_runs r JOIN folder_department_mappings m ON m.id = r.mapping_id LEFT JOIN users rq ON rq.id = r.requested_by
                 WHERE r.mapping_id = :mapping AND m.department_id = ANY(CAST(:authorized_department_ids AS uuid[]))
                 ORDER BY r.queued_at DESC, r.id DESC LIMIT %d',
                self::RUN_COLUMNS,
                max(1, min($limit, self::MAX_PER_PAGE)),
            ),
            ['mapping' => $mappingId, 'authorized_department_ids' => self::departmentArray($context)],
        );

        return array_values(array_filter(array_map(self::toRunView(...), $rows)));
    }

    public function trackedFiles(SecurityContext $context, string $mappingId, array $statuses = [], int $page = 1, int $perPage = 50): TrackedFilePage
    {
        $page = max(1, $page);
        $perPage = max(1, min($perPage, self::MAX_PER_PAGE));
        $mappingId = strtolower($mappingId);
        if (!$context->hasAuthorizedDepartments() || 1 !== preg_match(self::UUID_PATTERN, $mappingId)) {
            return TrackedFilePage::empty($page, $perPage);
        }

        $where = ' WHERE t.mapping_id = :mapping AND m.department_id = ANY(CAST(:authorized_department_ids AS uuid[]))';
        $params = ['mapping' => $mappingId, 'authorized_department_ids' => self::departmentArray($context)];
        if ([] !== $statuses) {
            // Valores del enum, sin comillas que escapar.
            $where .= \sprintf(" AND t.status IN ('%s')", implode("', '", array_map(static fn (TrackedFileStatus $s): string => $s->value, $statuses)));
        }
        $from = ' FROM tracked_remote_files t JOIN folder_department_mappings m ON m.id = t.mapping_id';

        $total = DbalRow::int($this->connection->fetchOne('SELECT count(*)'.$from.$where, $params));
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT t.id, t.external_id, t.remote_name, t.remote_mime_type, t.remote_size_bytes, t.remote_modified_at, t.status,
                        t.document_id, t.duplicate_of, t.detail, t.last_seen_at%s%s ORDER BY t.remote_name, t.id LIMIT %d OFFSET %d',
                $from,
                $where,
                $perPage,
                ($page - 1) * $perPage,
            ),
            $params,
        );

        return new TrackedFilePage(array_map(self::toTrackedFileView(...), $rows), $total, $page, $perPage);
    }

    /**
     * Los ids vienen validados como UUID por el SecurityContext: el literal
     * de array de PostgreSQL no necesita escapes.
     */
    private static function departmentArray(SecurityContext $context): string
    {
        return '{'.implode(',', $context->authorizedDepartmentIds()).'}';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toMappingView(array $row): FolderMappingView
    {
        $suspension = DbalRow::nullableString($row['suspension_reason']);
        $lastSyncStatus = DbalRow::nullableString($row['last_sync_status']);

        return new FolderMappingView(
            DbalRow::string($row['id']),
            DbalRow::string($row['connection_id']),
            DbalRow::string($row['connection_name']),
            SourceProvider::from(DbalRow::string($row['provider'])),
            DbalRow::string($row['principal_email']),
            DbalRow::string($row['remote_folder_id']),
            DbalRow::string($row['remote_folder_name']),
            DbalRow::nullableString($row['remote_drive_id']),
            DbalRow::string($row['department_id']),
            DbalRow::string($row['department_code']),
            DbalRow::string($row['department_name']),
            DbalRow::string($row['linked_by']),
            DbalRow::string($row['linked_by_name']),
            DbalRow::string($row['owner_id']),
            DbalRow::string($row['owner_name']),
            MappingStatus::from(DbalRow::string($row['status'])),
            null === $suspension ? null : SuspensionReason::from($suspension),
            DbalRow::nullableUtc($row['last_synced_at']),
            null === $lastSyncStatus ? null : SyncRunStatus::from($lastSyncStatus),
            DbalRow::utc($row['created_at']),
            self::toRunView($row),
            new TrackedFileCounts(
                DbalRow::int($row['pending']),
                DbalRow::int($row['tracked']),
                DbalRow::int($row['duplicate']),
                DbalRow::int($row['skipped']),
                DbalRow::int($row['failed']),
            ),
        );
    }

    /**
     * @param array<string, mixed> $row columnas run_* (RUN_COLUMNS); null si
     *                                  la vinculación no tiene ejecuciones
     */
    private static function toRunView(array $row): ?SyncRunView
    {
        if (null === $row['run_id']) {
            return null;
        }

        return new SyncRunView(
            DbalRow::string($row['run_id']),
            DbalRow::string($row['run_mapping_id']),
            SyncTrigger::from(DbalRow::string($row['run_trigger'])),
            DbalRow::nullableString($row['run_requested_by']),
            DbalRow::nullableString($row['run_requester_name']),
            SyncRunStatus::from(DbalRow::string($row['run_status'])),
            new SyncCounters(
                DbalRow::int($row['run_files_seen']),
                DbalRow::int($row['run_files_new']),
                DbalRow::int($row['run_files_changed']),
                DbalRow::int($row['run_files_unchanged']),
                DbalRow::int($row['run_files_removed']),
                DbalRow::int($row['run_files_skipped']),
                DbalRow::int($row['run_files_duplicate']),
            ),
            DbalRow::nullableString($row['run_error']),
            DbalRow::utc($row['run_queued_at']),
            DbalRow::nullableUtc($row['run_started_at']),
            DbalRow::nullableUtc($row['run_finished_at']),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toTrackedFileView(array $row): TrackedFileView
    {
        return new TrackedFileView(
            DbalRow::string($row['id']),
            DbalRow::string($row['external_id']),
            DbalRow::string($row['remote_name']),
            DbalRow::string($row['remote_mime_type']),
            DbalRow::nullableInt($row['remote_size_bytes']),
            DbalRow::utc($row['remote_modified_at']),
            TrackedFileStatus::from(DbalRow::string($row['status'])),
            DbalRow::nullableString($row['document_id']),
            DbalRow::nullableString($row['duplicate_of']),
            DbalRow::nullableString($row['detail']),
            DbalRow::utc($row['last_seen_at']),
        );
    }
}
