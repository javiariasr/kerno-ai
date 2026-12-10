<?php

declare(strict_types=1);

namespace App\Tests\Integration\AuditCompliance;

use Doctrine\DBAL\Connection;

/**
 * Lectura de audit_logs para las aserciones de los tests.
 */
final class AuditLogRows
{
    /**
     * @return list<array{event_id: string, timestamp_utc: string, user_id: ?string, user_email: ?string, department_ids_snapshot: list<string>, action_type: string, resource_id: ?string, metadata: array<string, mixed>}>
     */
    public static function all(Connection $connection, ?string $actionType = null): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT * FROM audit_logs'.(null === $actionType ? '' : ' WHERE action_type = :type').' ORDER BY timestamp_utc, event_id',
            null === $actionType ? [] : ['type' => $actionType],
        );

        /** @phpstan-ignore return.type (estructura fija de la tabla) */
        return array_map(static function (array $row): array {
            $row['department_ids_snapshot'] = json_decode((string) $row['department_ids_snapshot'], true, 512, \JSON_THROW_ON_ERROR);
            $row['metadata'] = json_decode((string) $row['metadata_json'], true, 512, \JSON_THROW_ON_ERROR);
            unset($row['metadata_json']);

            return $row;
        }, $rows);
    }

    /**
     * @return array{event_id: string, timestamp_utc: string, user_id: ?string, user_email: ?string, department_ids_snapshot: list<string>, action_type: string, resource_id: ?string, metadata: array<string, mixed>}
     */
    public static function single(Connection $connection, string $actionType): array
    {
        $rows = self::all($connection, $actionType);
        if (1 !== \count($rows)) {
            throw new \LogicException(\sprintf('Se esperaba una fila %s y hay %d.', $actionType, \count($rows)));
        }

        return $rows[0];
    }
}
