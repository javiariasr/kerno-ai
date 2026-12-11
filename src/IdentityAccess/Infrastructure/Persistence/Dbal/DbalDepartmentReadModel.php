<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Persistence\Dbal;

use App\IdentityAccess\Application\Department\DepartmentReadModel;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\Shared\Infrastructure\Persistence\Dbal\DbalRow;
use Doctrine\DBAL\Connection;

final readonly class DbalDepartmentReadModel implements DepartmentReadModel
{
    private const string SELECT = <<<'SQL'
        SELECT d.id, d.code, d.name, d.active, d.created_at, d.updated_at,
               (SELECT count(*) FROM user_departments ud WHERE ud.department_id = d.id) AS member_count
        FROM departments d
        SQL;

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function search(string $text, bool $includeInactive): array
    {
        $conditions = [];
        $params = [];
        if (!$includeInactive) {
            $conditions[] = 'd.active';
        }
        if ('' !== $text) {
            $conditions[] = '(d.code ILIKE :pattern OR d.name ILIKE :pattern)';
            $params['pattern'] = DbalRow::likePattern($text);
        }

        $sql = self::SELECT
            .([] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions))
            .' ORDER BY d.name, d.code';

        return array_map(self::toView(...), $this->connection->fetchAllAssociative($sql, $params));
    }

    public function byId(string $departmentId): ?DepartmentView
    {
        $row = $this->connection->fetchAssociative(self::SELECT.' WHERE d.id = :id', ['id' => $departmentId]);

        return false === $row ? null : self::toView($row);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toView(array $row): DepartmentView
    {
        return new DepartmentView(
            DbalRow::string($row['id']),
            DbalRow::string($row['code']),
            DbalRow::string($row['name']),
            DbalRow::bool($row['active']),
            DbalRow::int($row['member_count']),
            DbalRow::utc($row['created_at']),
            DbalRow::utc($row['updated_at']),
        );
    }
}
