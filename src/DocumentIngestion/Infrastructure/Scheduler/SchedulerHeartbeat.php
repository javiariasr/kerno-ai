<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Scheduler;

use Doctrine\DBAL\Connection;

/**
 * Último tick de cada schedule, en PostgreSQL: el servicio scheduler, la
 * web (/health) y la consola corren en contenedores distintos y solo
 * comparten la base de datos.
 */
final readonly class SchedulerHeartbeat
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function record(string $schedule, \DateTimeImmutable $at, int $intervalSeconds): void
    {
        $this->connection->executeStatement(
            'INSERT INTO scheduler_heartbeats (schedule_name, last_beat_at, interval_seconds) VALUES (:name, :at, :interval)
             ON CONFLICT (schedule_name) DO UPDATE SET last_beat_at = EXCLUDED.last_beat_at, interval_seconds = EXCLUDED.interval_seconds',
            ['name' => $schedule, 'at' => $at->format('Y-m-d H:i:sP'), 'interval' => $intervalSeconds],
        );
    }

    public function lastBeat(string $schedule): ?\DateTimeImmutable
    {
        $value = $this->connection->fetchOne('SELECT last_beat_at FROM scheduler_heartbeats WHERE schedule_name = ?', [$schedule]);

        return \is_string($value) ? new \DateTimeImmutable($value)->setTimezone(new \DateTimeZone('UTC')) : null;
    }
}
