<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Health;

use App\DocumentIngestion\Infrastructure\Scheduler\DocumentSyncSchedule;
use App\DocumentIngestion\Infrastructure\Scheduler\SchedulerHeartbeat;
use App\Shared\Infrastructure\Health\HealthCheckInterface;
use App\Shared\Infrastructure\Health\HealthCheckResult;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * El scheduler está vivo si su último latido tiene menos de tres
 * intervalos. Si no, el check queda degraded, no down: sin scheduler la
 * aplicación funciona y solo se retrasan las sincronizaciones programadas.
 */
final readonly class SchedulerHealthCheck implements HealthCheckInterface
{
    public const int MISSED_INTERVALS = 3;

    public function __construct(
        private SchedulerHeartbeat $heartbeat,
        private ClockInterface $clock,
        #[Autowire(env: 'int:DRIVE_SYNC_INTERVAL')]
        private int $intervalSeconds,
    ) {
    }

    public function name(): string
    {
        return 'scheduler';
    }

    public function check(): HealthCheckResult
    {
        $start = hrtime(true);
        $interval = $this->intervalSeconds;
        $details = ['schedule' => DocumentSyncSchedule::NAME, 'interval_seconds' => $interval];

        try {
            $lastBeat = $this->heartbeat->lastBeat(DocumentSyncSchedule::NAME);
        } catch (\Throwable $e) {
            return HealthCheckResult::degraded(self::elapsed($start), 'No se pudo leer el latido: '.$e::class, $details);
        }

        if (null === $lastBeat) {
            return HealthCheckResult::degraded(self::elapsed($start), 'El scheduler no ha registrado ningún latido.', $details);
        }

        $age = $this->clock->now()->getTimestamp() - $lastBeat->getTimestamp();
        $details['last_beat_at'] = $lastBeat->format(\DATE_ATOM);
        $details['seconds_since_last_beat'] = $age;
        if ($age > self::MISSED_INTERVALS * $interval) {
            return HealthCheckResult::degraded(self::elapsed($start), \sprintf('El scheduler lleva %d s sin latir (más de %d intervalos).', $age, self::MISSED_INTERVALS), $details);
        }

        return HealthCheckResult::up(self::elapsed($start), $details);
    }

    private static function elapsed(int $start): float
    {
        return (hrtime(true) - $start) / 1e6;
    }
}
