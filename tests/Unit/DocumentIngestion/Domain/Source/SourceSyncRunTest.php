<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSyncRun;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\SourceSyncRun;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\DocumentIngestion\Domain\Source\SyncCounters;
use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SourceSyncRunTest extends TestCase
{
    use SourceFixtures;

    public function testSuccessfulRun(): void
    {
        $run = self::queued();
        self::assertSame(SyncRunStatus::Queued, $run->status());
        self::assertTrue($run->status()->isActive());
        self::assertSame(SyncTrigger::Scheduled, $run->trigger());
        self::assertNull($run->requestedBy());
        self::assertEquals(self::at('10:00'), $run->queuedAt());
        self::assertEquals(SyncCounters::zero(), $run->counters());

        $run->start(self::at('10:01'));
        self::assertSame(SyncRunStatus::Running, $run->status());
        self::assertEquals(self::at('10:01'), $run->startedAt());

        $counters = new SyncCounters(seen: 52, new: 50, changed: 0, unchanged: 0, removed: 0, skipped: 1, duplicates: 1);
        $run->succeed($counters, self::at('10:03'));

        self::assertSame(SyncRunStatus::Succeeded, $run->status());
        self::assertFalse($run->status()->isActive());
        self::assertEquals($counters, $run->counters());
        self::assertEquals(self::at('10:03'), $run->finishedAt());
        self::assertNull($run->error());
    }

    public function testFailedRunKeepsTheErrorAndPartialCounters(): void
    {
        $run = self::queued();
        $run->start(self::at('10:01'));

        $run->fail('  Drive devolvió 503 al listar la página 3.  ', new SyncCounters(seen: 2000), self::at('10:02'));

        self::assertSame(SyncRunStatus::Failed, $run->status());
        self::assertSame('Drive devolvió 503 al listar la página 3.', $run->error());
        self::assertSame(2000, $run->counters()->seen);
        self::assertEquals(self::at('10:02'), $run->finishedAt());
    }

    public function testQueuedRunCanFailWithoutStarting(): void
    {
        $run = self::queued();
        $run->fail(str_repeat('x', 2000), null, self::at('11:00'));

        self::assertSame(SyncRunStatus::Failed, $run->status());
        self::assertNull($run->startedAt());
        self::assertSame(1000, mb_strlen((string) $run->error()));
        self::assertEquals(SyncCounters::zero(), $run->counters());
    }

    public function testFailureRequiresAnError(): void
    {
        $this->expectException(InvalidSyncRun::class);
        self::queued()->fail('  ', null, self::at('11:00'));
    }

    /**
     * @return iterable<string, array{\Closure(SourceSyncRun): void}>
     */
    public static function forbiddenTransitions(): iterable
    {
        $now = self::at('12:00');

        yield 'terminar sin empezar' => [static fn (SourceSyncRun $r) => $r->succeed(SyncCounters::zero(), $now)];
        yield 'empezar dos veces' => [static function (SourceSyncRun $r) use ($now): void {
            $r->start($now);
            $r->start($now);
        }];
        yield 'fallar una terminada' => [static function (SourceSyncRun $r) use ($now): void {
            $r->start($now);
            $r->succeed(SyncCounters::zero(), $now);
            $r->fail('tarde', null, $now);
        }];
        yield 'reabrir una fallida' => [static function (SourceSyncRun $r) use ($now): void {
            $r->fail('colgada', null, $now);
            $r->start($now);
        }];
    }

    /**
     * @param \Closure(SourceSyncRun): void $action
     */
    #[DataProvider('forbiddenTransitions')]
    public function testForbiddenTransitions(\Closure $action): void
    {
        $this->expectException(InvalidSourceTransition::class);
        $action(self::queued());
    }

    public function testManualRunRequiresTheRequester(): void
    {
        $run = SourceSyncRun::queue(new SyncRunId(self::RUN_1), new FolderMappingId(self::MAPPING), SyncTrigger::Manual, new SourceUserId(self::MANAGER), self::at('10:00'));
        self::assertSame(self::MANAGER, $run->requestedBy()?->value);

        $this->expectException(InvalidSyncRun::class);
        SourceSyncRun::queue(new SyncRunId(self::RUN_1), new FolderMappingId(self::MAPPING), SyncTrigger::Manual, null, self::at('10:00'));
    }

    public function testScheduledAndCliRunsActAsTheOwner(): void
    {
        foreach ([SyncTrigger::Scheduled, SyncTrigger::Cli] as $trigger) {
            try {
                SourceSyncRun::queue(new SyncRunId(self::RUN_1), new FolderMappingId(self::MAPPING), $trigger, new SourceUserId(self::MANAGER), self::at('10:00'));
                self::fail('Se esperaba InvalidSyncRun.');
            } catch (InvalidSyncRun) {
                self::assertFalse($trigger->requiresRequester());
            }
        }
    }

    public function testStaleDetection(): void
    {
        $run = self::queued();
        self::assertFalse($run->isStale(self::at('10:29'), 1800));
        self::assertTrue($run->isStale(self::at('10:30'), 1800), 'en cola desde hace 30 min');

        $run->start(self::at('10:20'));
        self::assertFalse($run->isStale(self::at('10:30'), 1800), 'cuenta desde que empezó');
        self::assertTrue($run->isStale(self::at('10:50'), 1800));

        $run->succeed(SyncCounters::zero(), self::at('10:51'));
        self::assertFalse($run->isStale(self::at('23:00'), 1800), 'una terminada nunca está colgada');
    }

    public function testStaleTimeoutMustBePositive(): void
    {
        $this->expectException(InvalidSyncRun::class);
        self::queued()->isStale(self::at('10:00'), 0);
    }

    private static function queued(): SourceSyncRun
    {
        return SourceSyncRun::queue(new SyncRunId(self::RUN_1), new FolderMappingId(self::MAPPING), SyncTrigger::Scheduled, null, self::at('10:00'));
    }
}
