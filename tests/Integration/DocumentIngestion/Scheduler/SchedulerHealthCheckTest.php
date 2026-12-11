<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Scheduler;

use App\DocumentIngestion\Application\Source\SyncDueMappings;
use App\DocumentIngestion\Infrastructure\Health\SchedulerHealthCheck;
use App\DocumentIngestion\Infrastructure\Scheduler\DocumentSyncSchedule;
use App\DocumentIngestion\Infrastructure\Scheduler\SchedulerHeartbeat;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;

/**
 * El latido se guarda en PostgreSQL tras cada tick de document_sync y
 * /health lo da por bueno durante tres intervalos (DRIVE_SYNC_INTERVAL=900
 * en .env).
 */
final class SchedulerHealthCheckTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const int INTERVAL = 900;

    private SchedulerHealthCheck $check;
    private SchedulerHeartbeat $heartbeat;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00 UTC'));
        $container = self::getContainer();
        $check = $container->get(SchedulerHealthCheck::class);
        $heartbeat = $container->get(SchedulerHeartbeat::class);
        \assert($check instanceof SchedulerHealthCheck && $heartbeat instanceof SchedulerHeartbeat);
        $this->check = $check;
        $this->heartbeat = $heartbeat;
    }

    public function testWithoutAnyHeartbeatTheSchedulerIsDegraded(): void
    {
        $result = $this->check->check();

        self::assertTrue($result->healthy, 'degraded no hace fallar /health');
        self::assertTrue($result->degraded);
        self::assertStringContainsString('ningún latido', (string) $result->error);
        self::assertSame(self::INTERVAL, $result->details['interval_seconds'] ?? null);
    }

    public function testATickRecordsTheHeartbeat(): void
    {
        $this->tick();

        self::assertEquals(new \DateTimeImmutable('2026-12-11 10:00:00 UTC'), $this->heartbeat->lastBeat(DocumentSyncSchedule::NAME));
        $result = $this->check->check();
        self::assertFalse($result->degraded);
        self::assertSame('up', $result->toArray()['status']);
    }

    public function testTicksOfOtherSchedulesAreIgnored(): void
    {
        $this->tick('otro');

        self::assertNull($this->heartbeat->lastBeat(DocumentSyncSchedule::NAME));
    }

    public function testItStaysHealthyForThreeIntervals(): void
    {
        $this->tick();
        Clock::get()->sleep(3 * self::INTERVAL);

        self::assertFalse($this->check->check()->degraded);
    }

    public function testItIsDegradedAfterThreeMissedIntervals(): void
    {
        $this->tick();
        Clock::get()->sleep(3 * self::INTERVAL + 1);

        $result = $this->check->check();
        self::assertTrue($result->degraded);
        self::assertSame(3 * self::INTERVAL + 1, $result->details['seconds_since_last_beat'] ?? null);
        self::assertStringContainsString('sin latir', (string) $result->error);
    }

    public function testANewTickMakesItHealthyAgain(): void
    {
        $this->tick();
        Clock::get()->sleep(4 * self::INTERVAL);
        $this->tick();

        self::assertFalse($this->check->check()->degraded);
    }

    private function tick(string $schedule = DocumentSyncSchedule::NAME): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        \assert($dispatcher instanceof EventDispatcherInterface);
        $context = new MessageContext($schedule, 'tick', new PeriodicalTrigger(self::INTERVAL), Clock::get()->now());
        $dispatcher->dispatch(new PostRunEvent(new DocumentSyncSchedule(self::INTERVAL), $context, new SyncDueMappings()));
    }
}
