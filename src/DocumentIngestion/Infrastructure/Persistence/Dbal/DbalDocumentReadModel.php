<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Dbal;

use App\DocumentIngestion\Application\Query\DocumentListCriteria;
use App\DocumentIngestion\Application\Query\DocumentPage;
use App\DocumentIngestion\Application\Query\DocumentReadModel;
use App\DocumentIngestion\Application\Query\DocumentView;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Infrastructure\Persistence\Dbal\DbalRow;
use Doctrine\DBAL\Connection;

/**
 * El aislamiento departamental se aplica siempre en el WHERE, con
 * department_id = ANY(:authorized_department_ids) a partir del
 * SecurityContext: ninguna fila de otro departamento llega a PHP. El nombre
 * del departamento y del usuario se leen de las tablas de IdentityAccess, a
 * las que documents ya está ligada por FK (D12).
 */
final readonly class DbalDocumentReadModel implements DocumentReadModel
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private const string SELECT = <<<'SQL'
        SELECT d.id, d.department_id, dep.code AS department_code, dep.name AS department_name,
               d.original_filename, d.format, d.size_bytes, d.content_hash_sha256, d.status, d.failure_reason, d.failure_detail,
               d.attempts, d.generation, d.page_count, d.chunk_count, d.embedding_model,
               d.uploaded_by, u.full_name AS uploader_name, d.uploaded_at, d.last_indexed_at, d.updated_at,
               d.source, d.external_id
        FROM documents d
        JOIN departments dep ON dep.id = d.department_id
        JOIN users u ON u.id = d.uploaded_by
        SQL;

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function list(SecurityContext $context, DocumentListCriteria $criteria): DocumentPage
    {
        if (!$context->hasAuthorizedDepartments()) {
            return DocumentPage::empty($criteria);
        }

        [$conditions, $params] = self::authorizedScope($context);
        if (null !== $criteria->departmentId) {
            if (1 !== preg_match(self::UUID_PATTERN, strtolower($criteria->departmentId))) {
                return DocumentPage::empty($criteria);
            }
            $conditions[] = 'd.department_id = :department_id';
            $params['department_id'] = strtolower($criteria->departmentId);
        }
        if (null !== $criteria->status) {
            $conditions[] = 'd.status = :status';
            $params['status'] = $criteria->status->value;
        }
        if (null !== $criteria->updatedBefore) {
            $conditions[] = 'd.updated_at < :updated_before';
            $params['updated_before'] = $criteria->updatedBefore->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        }
        if ('' !== $criteria->text) {
            $conditions[] = 'd.original_filename ILIKE :pattern';
            $params['pattern'] = DbalRow::likePattern($criteria->text);
        }
        $where = ' WHERE '.implode(' AND ', $conditions);

        $total = DbalRow::int($this->connection->fetchOne('SELECT count(*) FROM documents d'.$where, $params));
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('%s%s ORDER BY d.uploaded_at DESC, d.id DESC LIMIT %d OFFSET %d', self::SELECT, $where, $criteria->perPage, $criteria->offset()),
            $params,
        );

        return new DocumentPage(array_map(self::toView(...), $rows), $total, $criteria->page, $criteria->perPage);
    }

    public function byId(SecurityContext $context, string $documentId): ?DocumentView
    {
        $documentId = strtolower($documentId);
        if (!$context->hasAuthorizedDepartments() || 1 !== preg_match(self::UUID_PATTERN, $documentId)) {
            return null;
        }

        [$conditions, $params] = self::authorizedScope($context);
        $conditions[] = 'd.id = :id';
        $params['id'] = $documentId;

        $row = $this->connection->fetchAssociative(self::SELECT.' WHERE '.implode(' AND ', $conditions), $params);

        return false === $row ? null : self::toView($row);
    }

    /**
     * Condiciones comunes a toda lectura: departamentos autorizados y
     * documentos no borrados.
     *
     * @return array{list<string>, array<string, string>}
     */
    private static function authorizedScope(SecurityContext $context): array
    {
        return [
            [
                'd.department_id = ANY(CAST(:authorized_department_ids AS uuid[]))',
                'd.status <> :deleted',
            ],
            [
                // Los ids vienen validados como UUID por el SecurityContext:
                // el literal de array de PostgreSQL no necesita escapes.
                'authorized_department_ids' => '{'.implode(',', $context->authorizedDepartmentIds()).'}',
                'deleted' => DocumentStatus::Deleted->value,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toView(array $row): DocumentView
    {
        return new DocumentView(
            DbalRow::string($row['id']),
            DbalRow::string($row['department_id']),
            DbalRow::string($row['department_code']),
            DbalRow::string($row['department_name']),
            DbalRow::string($row['original_filename']),
            DbalRow::string($row['format']),
            DbalRow::int($row['size_bytes']),
            DbalRow::string($row['content_hash_sha256']),
            DocumentStatus::from(DbalRow::string($row['status'])),
            DbalRow::nullableString($row['failure_reason']),
            DbalRow::nullableString($row['failure_detail']),
            DbalRow::int($row['attempts']),
            DbalRow::int($row['generation']),
            DbalRow::nullableInt($row['page_count']),
            DbalRow::int($row['chunk_count']),
            DbalRow::nullableString($row['embedding_model']),
            DbalRow::string($row['uploaded_by']),
            DbalRow::string($row['uploader_name']),
            DbalRow::utc($row['uploaded_at']),
            DbalRow::nullableUtc($row['last_indexed_at']),
            DbalRow::utc($row['updated_at']),
            DbalRow::string($row['source']),
            DbalRow::nullableString($row['external_id']),
        );
    }
}
