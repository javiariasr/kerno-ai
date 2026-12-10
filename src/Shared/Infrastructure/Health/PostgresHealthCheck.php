<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use Doctrine\DBAL\Connection;

/**
 * PostgreSQL 17 + pgvector: conexión, versión del servidor y extensión
 * `vector` (se crea si no existe, como pide la puesta en marcha).
 */
final readonly class PostgresHealthCheck implements HealthCheckInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function name(): string
    {
        return 'postgresql';
    }

    public function check(): HealthCheckResult
    {
        $start = hrtime(true);

        try {
            $this->connection->executeStatement('CREATE EXTENSION IF NOT EXISTS vector');

            $serverVersion = $this->connection->fetchOne('SHOW server_version');
            $vectorVersion = $this->connection->fetchOne(
                "SELECT extversion FROM pg_extension WHERE extname = 'vector'"
            );

            if (false === $vectorVersion) {
                return HealthCheckResult::down(self::elapsedMs($start), 'La extensión vector no está instalada.');
            }

            return HealthCheckResult::up(self::elapsedMs($start), [
                'server_version' => \is_scalar($serverVersion) ? (string) $serverVersion : null,
                'vector_version' => \is_scalar($vectorVersion) ? (string) $vectorVersion : null,
            ]);
        } catch (\Throwable $e) {
            return HealthCheckResult::down(self::elapsedMs($start), $e->getMessage());
        }
    }

    private static function elapsedMs(int|float $start): float
    {
        return (hrtime(true) - $start) / 1_000_000;
    }
}
