<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Dbal;

use App\DocumentIngestion\Application\Query\Source\SourceConnectionReadModel;
use App\DocumentIngestion\Application\Query\Source\SourceConnectionView;
use App\DocumentIngestion\Domain\Source\ConnectionStatus;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\Shared\Infrastructure\Persistence\Dbal\DbalRow;
use Doctrine\DBAL\Connection;

/**
 * La columna encrypted_credentials no aparece en ninguna consulta (D14).
 */
final readonly class DbalSourceConnectionReadModel implements SourceConnectionReadModel
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private const string SELECT = <<<'SQL'
        SELECT c.id, c.provider, c.name, c.principal_email, c.status, c.last_checked_at, c.last_error,
               c.created_by, u.full_name AS creator_name, c.created_at,
               (SELECT count(*) FROM folder_department_mappings m WHERE m.connection_id = c.id) AS mapping_count
        FROM source_connections c
        JOIN users u ON u.id = c.created_by
        SQL;

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function list(): array
    {
        return array_map(self::toView(...), $this->connection->fetchAllAssociative(self::SELECT.' ORDER BY c.name, c.id'));
    }

    public function byId(string $connectionId): ?SourceConnectionView
    {
        $connectionId = strtolower($connectionId);
        if (1 !== preg_match(self::UUID_PATTERN, $connectionId)) {
            return null;
        }

        $row = $this->connection->fetchAssociative(self::SELECT.' WHERE c.id = :id', ['id' => $connectionId]);

        return false === $row ? null : self::toView($row);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toView(array $row): SourceConnectionView
    {
        return new SourceConnectionView(
            DbalRow::string($row['id']),
            SourceProvider::from(DbalRow::string($row['provider'])),
            DbalRow::string($row['name']),
            DbalRow::string($row['principal_email']),
            ConnectionStatus::from(DbalRow::string($row['status'])),
            DbalRow::utc($row['last_checked_at']),
            DbalRow::nullableString($row['last_error']),
            DbalRow::string($row['created_by']),
            DbalRow::string($row['creator_name']),
            DbalRow::utc($row['created_at']),
            DbalRow::int($row['mapping_count']),
        );
    }
}
