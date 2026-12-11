<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Persistence\Dbal;

use App\IdentityAccess\Application\User\UserReadModel;
use App\IdentityAccess\Application\User\UserSearchCriteria;
use App\IdentityAccess\Application\User\View\UserDepartmentView;
use App\IdentityAccess\Application\User\View\UserPage;
use App\IdentityAccess\Application\User\View\UserSecurityProfile;
use App\IdentityAccess\Application\User\View\UserView;
use App\Shared\Infrastructure\Persistence\Dbal\DbalRow;
use Doctrine\DBAL\Connection;

final readonly class DbalUserReadModel implements UserReadModel
{
    private const string SELECT = <<<'SQL'
        SELECT u.id, u.email, u.full_name, u.role, u.active, u.created_at, u.updated_at,
               (SELECT COALESCE(json_agg(json_build_object('id', d.id, 'code', d.code, 'name', d.name, 'active', d.active) ORDER BY d.code), '[]'::json)
                FROM user_departments ud
                JOIN departments d ON d.id = ud.department_id
                WHERE ud.user_id = u.id) AS departments
        FROM users u
        SQL;

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function search(UserSearchCriteria $criteria): UserPage
    {
        $conditions = [];
        $params = [];
        if ('' !== $criteria->text) {
            $conditions[] = '(u.email ILIKE :pattern OR u.full_name ILIKE :pattern)';
            $params['pattern'] = DbalRow::likePattern($criteria->text);
        }
        if (null !== $criteria->departmentId) {
            $conditions[] = 'EXISTS (SELECT 1 FROM user_departments f WHERE f.user_id = u.id AND f.department_id = :department_id)';
            $params['department_id'] = $criteria->departmentId;
        }
        if (null !== $criteria->role) {
            $conditions[] = 'u.role = :role';
            $params['role'] = $criteria->role;
        }
        if (null !== $criteria->active) {
            $conditions[] = 'u.active = :active';
            $params['active'] = $criteria->active ? 'true' : 'false';
        }
        $where = [] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions);

        $total = DbalRow::int($this->connection->fetchOne('SELECT count(*) FROM users u'.$where, $params));
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('%s%s ORDER BY u.full_name, u.email LIMIT %d OFFSET %d', self::SELECT, $where, $criteria->perPage, $criteria->offset()),
            $params,
        );

        return new UserPage(array_map(self::toView(...), $rows), $total, $criteria->page, $criteria->perPage);
    }

    public function byId(string $userId): ?UserView
    {
        $row = $this->connection->fetchAssociative(self::SELECT.' WHERE u.id = :id', ['id' => $userId]);

        return false === $row ? null : self::toView($row);
    }

    public function securityProfileOf(string $userId): ?UserSecurityProfile
    {
        // El filtro d.active va en SQL: un departamento desactivado deja de
        // conceder acceso sin que su id llegue a cargarse en PHP.
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT u.id, u.email, u.role, u.active,
                       (SELECT COALESCE(json_agg(ud.department_id ORDER BY ud.department_id), '[]'::json)
                        FROM user_departments ud
                        JOIN departments d ON d.id = ud.department_id AND d.active
                        WHERE ud.user_id = u.id) AS department_ids
                FROM users u
                WHERE u.id = :id
                SQL,
            ['id' => $userId],
        );
        if (false === $row) {
            return null;
        }

        return new UserSecurityProfile(
            DbalRow::string($row['id']),
            DbalRow::string($row['email']),
            DbalRow::string($row['role']),
            DbalRow::bool($row['active']),
            array_map(static fn (array $item): string => DbalRow::string($item['value']), DbalRow::jsonList($row['department_ids'])),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toView(array $row): UserView
    {
        return new UserView(
            DbalRow::string($row['id']),
            DbalRow::string($row['email']),
            DbalRow::string($row['full_name']),
            DbalRow::string($row['role']),
            DbalRow::bool($row['active']),
            array_map(
                static fn (array $d): UserDepartmentView => new UserDepartmentView(
                    DbalRow::string($d['id']),
                    DbalRow::string($d['code']),
                    DbalRow::string($d['name']),
                    DbalRow::bool($d['active']),
                ),
                DbalRow::jsonList($row['departments']),
            ),
            DbalRow::utc($row['created_at']),
            DbalRow::utc($row['updated_at']),
        );
    }
}
