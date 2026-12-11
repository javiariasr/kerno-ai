<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\MappingStatus;
use App\DocumentIngestion\Domain\Source\RemoteFolder;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceSyncRun;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\DocumentIngestion\Domain\Source\SuspensionReason;
use App\DocumentIngestion\Domain\Source\SyncCounters;
use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use PHPUnit\Framework\TestCase;

final class FolderDepartmentMappingTest extends TestCase
{
    use SourceFixtures;

    private const string FOLDER = '1FolderComercial';

    public function testLinkedMappingStartsActiveAndOwnedByWhoLinkedIt(): void
    {
        $mapping = self::mapping();

        self::assertSame(self::MAPPING, $mapping->id()->value);
        self::assertSame(self::CONNECTION, $mapping->connectionId()->value);
        self::assertSame(self::FOLDER, $mapping->remoteFolderId()->value);
        self::assertSame('02_Comercial', $mapping->remoteFolderName());
        self::assertSame('0ADriveCompartida', $mapping->remoteDriveId()?->value);
        self::assertSame(self::DEPARTMENT, $mapping->departmentId()->value);
        self::assertSame(self::MANAGER, $mapping->linkedBy()->value);
        self::assertSame(self::MANAGER, $mapping->ownerId()->value);
        self::assertTrue($mapping->isOwnedBy(new SourceUserId(self::MANAGER)));
        self::assertSame(MappingStatus::Active, $mapping->status());
        self::assertTrue($mapping->isSyncable());
        self::assertNull($mapping->suspensionReason());
        self::assertNull($mapping->lastSyncedAt());
        self::assertNull($mapping->lastSyncStatus());
        self::assertEquals(self::at('10:00'), $mapping->createdAt());
    }

    public function testPauseAndResumeAreIdempotent(): void
    {
        $mapping = self::mapping();

        $mapping->pause(self::at('11:00'));
        $mapping->pause(self::at('11:30'));
        self::assertSame(MappingStatus::Paused, $mapping->status());
        self::assertFalse($mapping->isSyncable());
        self::assertEquals(self::at('11:00'), $mapping->updatedAt());

        $mapping->resume(self::at('12:00'));
        $mapping->resume(self::at('12:30'));
        self::assertSame(MappingStatus::Active, $mapping->status());
        self::assertEquals(self::at('12:00'), $mapping->updatedAt());
    }

    public function testSuspendedMappingCannotBePausedOrResumed(): void
    {
        foreach (['pause', 'resume'] as $action) {
            $mapping = self::mapping();
            $mapping->suspend(SuspensionReason::OwnerNotAuthorized, self::at('11:00'));

            try {
                $mapping->{$action}(self::at('12:00'));
                self::fail('Se esperaba InvalidSourceTransition.');
            } catch (InvalidSourceTransition) {
                self::assertSame(MappingStatus::Suspended, $mapping->status());
            }
        }
    }

    public function testPausedMappingCanBeSuspended(): void
    {
        $mapping = self::mapping();
        $mapping->pause(self::at('11:00'));

        $mapping->suspend(SuspensionReason::OwnerNotAuthorized, self::at('12:00'));
        $mapping->suspend(SuspensionReason::OwnerNotAuthorized, self::at('13:00'));

        self::assertSame(MappingStatus::Suspended, $mapping->status());
        self::assertSame(SuspensionReason::OwnerNotAuthorized, $mapping->suspensionReason());
        self::assertFalse($mapping->isSyncable());
        self::assertEquals(self::at('12:00'), $mapping->updatedAt());
    }

    public function testAdoptingASuspendedMappingReactivatesItWithTheNewOwner(): void
    {
        $mapping = self::mapping();
        $mapping->suspend(SuspensionReason::OwnerNotAuthorized, self::at('11:00'));

        $mapping->adopt(new SourceUserId(self::OTHER_MANAGER), self::at('12:00'));

        self::assertSame(MappingStatus::Active, $mapping->status());
        self::assertNull($mapping->suspensionReason());
        self::assertSame(self::OTHER_MANAGER, $mapping->ownerId()->value);
        self::assertSame(self::MANAGER, $mapping->linkedBy()->value, 'linkedBy no cambia');
        self::assertEquals(self::at('12:00'), $mapping->updatedAt());
    }

    public function testAdoptingAPausedMappingKeepsItPaused(): void
    {
        $mapping = self::mapping();
        $mapping->pause(self::at('11:00'));

        $mapping->adopt(new SourceUserId(self::OTHER_MANAGER), self::at('12:00'));

        self::assertSame(MappingStatus::Paused, $mapping->status());
        self::assertTrue($mapping->isOwnedBy(new SourceUserId(self::OTHER_MANAGER)));
    }

    public function testAdoptingYourOwnActiveMappingDoesNothing(): void
    {
        $mapping = self::mapping();
        $mapping->adopt(new SourceUserId(self::MANAGER), self::at('12:00'));

        self::assertEquals(self::at('10:00'), $mapping->updatedAt());
    }

    /**
     * El propietario recupera el acceso y la asume él mismo.
     */
    public function testTheSameOwnerCanAdoptASuspendedMapping(): void
    {
        $mapping = self::mapping();
        $mapping->suspend(SuspensionReason::OwnerNotAuthorized, self::at('11:00'));

        $mapping->adopt(new SourceUserId(self::MANAGER), self::at('12:00'));

        self::assertSame(MappingStatus::Active, $mapping->status());
    }

    public function testRefreshFolderUpdatesNameAndDrive(): void
    {
        $mapping = self::mapping();

        $mapping->refreshFolder(new RemoteFolder(new RemoteId(self::FOLDER), '02_Comercial', new RemoteId('0ADriveCompartida')), self::at('11:00'));
        self::assertEquals(self::at('10:00'), $mapping->updatedAt(), 'sin cambios no se toca');

        $mapping->refreshFolder(new RemoteFolder(new RemoteId(self::FOLDER), '02 Comercial y Ventas'), self::at('12:00'));
        self::assertSame('02 Comercial y Ventas', $mapping->remoteFolderName());
        self::assertNull($mapping->remoteDriveId());
        self::assertEquals(self::at('12:00'), $mapping->updatedAt());
    }

    public function testRefreshFolderRejectsAnotherFolder(): void
    {
        $this->expectException(InvalidRemoteReference::class);
        self::mapping()->refreshFolder(new RemoteFolder(new RemoteId('otra'), 'Otra'), self::at('11:00'));
    }

    public function testRecordsTheResultOfFinishedRuns(): void
    {
        $mapping = self::mapping();

        $succeeded = self::queuedRun(self::RUN_1);
        $succeeded->start(self::at('11:00'));
        $succeeded->succeed(new SyncCounters(seen: 3), self::at('11:05'));
        $mapping->recordSyncResult($succeeded);

        self::assertSame(SyncRunStatus::Succeeded, $mapping->lastSyncStatus());
        self::assertEquals(self::at('11:05'), $mapping->lastSyncedAt());

        $failed = self::queuedRun(self::RUN_2);
        $failed->start(self::at('12:00'));
        $failed->fail('Drive no responde', null, self::at('12:01'));
        $mapping->recordSyncResult($failed);

        self::assertSame(SyncRunStatus::Failed, $mapping->lastSyncStatus());
        self::assertEquals(self::at('11:05'), $mapping->lastSyncedAt(), 'lastSyncedAt es la última que terminó bien');
        self::assertEquals(self::at('12:01'), $mapping->updatedAt());
    }

    public function testRejectsUnfinishedRunsAndRunsOfOtherMappings(): void
    {
        $mapping = self::mapping();

        $running = self::queuedRun(self::RUN_1);
        $running->start(self::at('11:00'));
        try {
            $mapping->recordSyncResult($running);
            self::fail('Se esperaba InvalidSourceTransition.');
        } catch (InvalidSourceTransition) {
        }

        $other = SourceSyncRun::queue(new SyncRunId(self::RUN_2), new FolderMappingId(self::OTHER_MAPPING), SyncTrigger::Scheduled, null, self::at('11:00'));
        $other->fail('colgada', null, self::at('12:00'));

        $this->expectException(InvalidSourceTransition::class);
        $mapping->recordSyncResult($other);
    }

    private static function mapping(): FolderDepartmentMapping
    {
        return FolderDepartmentMapping::link(
            new FolderMappingId(self::MAPPING),
            new SourceConnectionId(self::CONNECTION),
            new RemoteFolder(new RemoteId(self::FOLDER), '02_Comercial', new RemoteId('0ADriveCompartida')),
            new OwningDepartmentId(self::DEPARTMENT),
            new SourceUserId(self::MANAGER),
            self::at('10:00'),
        );
    }

    private static function queuedRun(string $id): SourceSyncRun
    {
        return SourceSyncRun::queue(new SyncRunId($id), new FolderMappingId(self::MAPPING), SyncTrigger::Scheduled, null, self::at('10:59'));
    }
}
