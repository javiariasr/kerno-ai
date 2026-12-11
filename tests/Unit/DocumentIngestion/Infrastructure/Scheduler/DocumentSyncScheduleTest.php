<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\Scheduler;

use App\DocumentIngestion\Application\Source\SyncDueMappings;
use App\DocumentIngestion\Infrastructure\Scheduler\DocumentSyncSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

final class DocumentSyncScheduleTest extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function intervals(): iterable
    {
        yield 'por defecto, 15 minutos' => [900];
        yield '5 minutos' => [300];
    }

    #[DataProvider('intervals')]
    public function testTicksOncePerInterval(int $interval): void
    {
        $clock = new MockClock('2026-12-11 10:00:00 UTC');
        $generator = new MessageGenerator(new DocumentSyncSchedule($interval), DocumentSyncSchedule::NAME, $clock);

        self::assertSame([], self::messages($generator), 'el primer tick llega al cabo de un intervalo');

        $clock->sleep($interval - 1);
        self::assertSame([], self::messages($generator));

        $clock->sleep(1);
        $messages = self::messages($generator);
        self::assertEquals([new SyncDueMappings('scheduled', intdiv($interval, 2))], $messages);

        $clock->sleep($interval / 2);
        self::assertSame([], self::messages($generator), 'nada a mitad de intervalo');

        $clock->sleep($interval / 2);
        self::assertCount(1, self::messages($generator));
    }

    public function testTheTickAsksForMappingsNotSyncedInHalfAnInterval(): void
    {
        $message = DocumentSyncSchedule::tick(900);

        self::assertSame('scheduled', $message->trigger);
        self::assertSame(450, $message->minIntervalSeconds);
        self::assertSame('cli', DocumentSyncSchedule::tick(900, 'cli')->trigger);
    }

    public function testRejectsAnIntervalBelowOneMinute(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DRIVE_SYNC_INTERVAL');
        new DocumentSyncSchedule(59);
    }

    public function testReturnsTheSameScheduleEveryTime(): void
    {
        $schedule = new DocumentSyncSchedule(900);

        self::assertSame($schedule->getSchedule(), $schedule->getSchedule());
    }

    /**
     * @return list<object>
     */
    private static function messages(MessageGenerator $generator): array
    {
        $messages = [];
        foreach ($generator->getMessages() as $message) {
            $messages[] = $message;
        }

        return $messages;
    }
}
