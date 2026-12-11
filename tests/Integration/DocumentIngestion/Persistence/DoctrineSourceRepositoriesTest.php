<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Persistence;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Source\ConnectionStatus;
use App\DocumentIngestion\Domain\Source\Exception\FolderAlreadyLinked;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionAlreadyExists;
use App\DocumentIngestion\Domain\Source\Exception\SyncAlreadyInProgress;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\MappingStatus;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\DocumentIngestion\Domain\Source\SuspensionReason;
use App\DocumentIngestion\Domain\Source\SyncCounters;
use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFile;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileId;
use App\DocumentIngestion\Infrastructure\Persistence\Doctrine\DoctrineFolderDepartmentMappingRepository;
use App\DocumentIngestion\Infrastructure\Persistence\Doctrine\DoctrineSourceConnectionRepository;
use App\DocumentIngestion\Infrastructure\Persistence\Doctrine\DoctrineSourceSyncRunRepository;
use App\DocumentIngestion\Infrastructure\Persistence\Doctrine\DoctrineTrackedRemoteFileRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class DoctrineSourceRepositoriesTest extends SourcePersistenceTestCase
{
    private const string FILE_A = '019b1000-0000-7000-8000-00000000f0a1';
    private const string FILE_B = '019b1000-0000-7000-8000-00000000f0a2';
    private const string DOC_A = '019b1000-0000-7000-8000-00000000a001';
    private const string DOC_B = '019b1000-0000-7000-8000-00000000a002';

    private DoctrineSourceConnectionRepository $connections;
    private DoctrineFolderDepartmentMappingRepository $mappings;
    private DoctrineTrackedRemoteFileRepository $files;
    private DoctrineSourceSyncRunRepository $runs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connections = new DoctrineSourceConnectionRepository($this->entityManager);
        $this->mappings = new DoctrineFolderDepartmentMappingRepository($this->entityManager);
        $this->files = new DoctrineTrackedRemoteFileRepository($this->entityManager);
        $this->runs = new DoctrineSourceSyncRunRepository($this->entityManager);
    }

    public function testConnectionRoundTrip(): void
    {
        $connection = $this->connections->ofId(new SourceConnectionId(self::CONNECTION));
        self::assertNotNull($connection);
        $connection->markInvalid('invalid_grant', self::t1());
        $this->connections->save($connection);
        $this->entityManager->clear();

        $loaded = $this->connections->ofId(new SourceConnectionId(self::CONNECTION));

        self::assertNotNull($loaded);
        self::assertSame('Drive de la empresa', $loaded->name());
        self::assertSame(self::CIPHERTEXT, $loaded->credentials()->value);
        self::assertSame(self::SERVICE_ACCOUNT, $loaded->principalEmail());
        self::assertSame(ConnectionStatus::Invalid, $loaded->status());
        self::assertSame('invalid_grant', $loaded->lastError());
        self::assertSame(self::UPLOADER, $loaded->createdBy()->value);
        self::assertEquals(self::t1(), $loaded->lastCheckedAt());
        self::assertEquals(self::t0(), $loaded->createdAt());
    }

    public function testSameServiceAccountCannotBeRegisteredTwice(): void
    {
        $this->expectException(SourceConnectionAlreadyExists::class);
        $this->connections->save(self::connection('019b1000-0000-7000-8000-0000000000c2'));
    }

    public function testCredentialsAreNeverStoredInClear(): void
    {
        $this->assertCheckViolation('chk_source_connections_credentials', fn () => $this->connection->executeStatement(
            'UPDATE source_connections SET encrypted_credentials = :json WHERE id = :id',
            ['json' => '{"type":"service_account","private_key":"-----BEGIN PRIVATE KEY-----"}', 'id' => self::CONNECTION],
        ));
    }

    public function testMappingRoundTrip(): void
    {
        $mapping = self::mapping();
        $mapping->suspend(SuspensionReason::OwnerNotAuthorized, self::t1());
        $mapping->adopt(new SourceUserId(self::TECHNICIAN), self::t1());
        $run = self::syncRun();
        $run->start(self::t1());
        $run->succeed(SyncCounters::zero(), self::t1());
        $mapping->recordSyncResult($run);
        $this->mappings->save($mapping);
        $this->entityManager->clear();

        $loaded = $this->mappings->ofId(new FolderMappingId(self::MAPPING_COMMERCIAL));

        self::assertNotNull($loaded);
        self::assertSame(self::CONNECTION, $loaded->connectionId()->value);
        self::assertSame('1FolderComercial', $loaded->remoteFolderId()->value);
        self::assertSame('02_Comercial', $loaded->remoteFolderName());
        self::assertNull($loaded->remoteDriveId());
        self::assertSame(self::COMMERCIAL, $loaded->departmentId()->value);
        self::assertSame(self::UPLOADER, $loaded->linkedBy()->value);
        self::assertSame(self::TECHNICIAN, $loaded->ownerId()->value);
        self::assertSame(MappingStatus::Active, $loaded->status());
        self::assertNull($loaded->suspensionReason());
        self::assertSame(SyncRunStatus::Succeeded, $loaded->lastSyncStatus());
        self::assertEquals(self::t1(), $loaded->lastSyncedAt());
    }

    public function testSameFolderCannotBeLinkedTwiceToTheSameDepartment(): void
    {
        $this->mappings->save(self::mapping());

        $this->expectException(FolderAlreadyLinked::class);
        $this->mappings->save(self::mapping('019b1000-0000-7000-8000-0000000000e9'));
    }

    public function testSameFolderCanBeLinkedToAnotherDepartment(): void
    {
        $this->mappings->save(self::mapping());
        $this->mappings->save(self::mapping(self::MAPPING_TECHNICAL, self::TECHNICAL));

        self::assertSame(2, $this->fetchInt("SELECT count(*) FROM folder_department_mappings WHERE remote_folder_id = '1FolderComercial'"));
    }

    public function testMappingRequiresAnExistingDepartment(): void
    {
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->mappings->save(self::mapping(departmentId: '019b1000-0000-7000-8000-0000000000d9'));
    }

    public function testActiveIdsAndMappingsByOwner(): void
    {
        $paused = self::mapping(self::MAPPING_TECHNICAL, self::TECHNICAL, '1FolderTecnico', owner: self::TECHNICIAN);
        $paused->pause(self::t1());
        $suspended = self::mapping('019b1000-0000-7000-8000-0000000000e3', self::COMMERCIAL, '1Otra');
        $suspended->suspend(SuspensionReason::OwnerNotAuthorized, self::t1());
        $this->persistAll(self::mapping(), $paused, $suspended);

        self::assertEquals([new FolderMappingId(self::MAPPING_COMMERCIAL)], $this->mappings->activeIds());

        $owned = $this->mappings->notSuspendedOwnedBy(new SourceUserId(self::UPLOADER));
        self::assertSame([self::MAPPING_COMMERCIAL], array_map(static fn ($m) => $m->id()->value, $owned));
        self::assertSame([self::MAPPING_TECHNICAL], array_map(static fn ($m) => $m->id()->value, $this->mappings->notSuspendedOwnedBy(new SourceUserId(self::TECHNICIAN))));
    }

    public function testTrackedFileRoundTripAndLookups(): void
    {
        $this->insertDocument(self::document(self::DOC_A, self::COMMERCIAL, 'contenido a'));
        $this->persistAll(self::mapping());
        $file = self::tracked(self::FILE_A, '1DriveFileA');
        $file->markImported(new DocumentId(self::DOC_A), new ContentHash(hash('sha256', 'contenido a')), self::t1());
        $this->files->save($file);
        $this->files->save(self::tracked(self::FILE_B, '1DriveFileB', 'Hoja', mimeType: 'application/vnd.google-apps.spreadsheet', size: null));
        $this->entityManager->clear();

        $loaded = $this->files->ofId(new TrackedRemoteFileId(self::FILE_A));
        self::assertNotNull($loaded);
        self::assertSame('1DriveFileA', $loaded->externalId()->value);
        self::assertSame('Tarifas.pdf', $loaded->remoteName()->value);
        self::assertSame('application/pdf', $loaded->remoteMimeType());
        self::assertSame(2048, $loaded->remoteSizeBytes());
        self::assertSame(TrackedFileStatus::Tracked, $loaded->status());
        self::assertSame(self::DOC_A, $loaded->documentId()?->value);
        self::assertSame(hash('sha256', 'contenido a'), $loaded->contentHash()?->value);
        self::assertTrue($loaded->wasSeenIn(new SyncRunId(self::RUN_1)));
        self::assertEquals(self::t0(), $loaded->remoteModifiedAt());

        $native = $this->files->ofMappingAndExternalId(new FolderMappingId(self::MAPPING_COMMERCIAL), new RemoteId('1DriveFileB'));
        self::assertNotNull($native);
        self::assertNull($native->remoteSizeBytes());
        self::assertSame(TrackedFileStatus::SkippedUnsupported, $native->status(), 'sin formato de exportación no es importable');

        self::assertCount(2, $this->files->ofMapping(new FolderMappingId(self::MAPPING_COMMERCIAL)));
        self::assertSame(self::FILE_A, $this->files->ofDocument(new DocumentId(self::DOC_A))?->id()->value);
        self::assertNull($this->files->ofMappingAndExternalId(new FolderMappingId(self::MAPPING_COMMERCIAL), new RemoteId('otro')));
    }

    public function testDuplicateFileRoundTrip(): void
    {
        $this->insertDocument(self::document(self::DOC_B, self::COMMERCIAL, 'original'));
        $this->persistAll(self::mapping());
        $file = self::tracked(self::FILE_A, '1DriveFileA');
        $file->markDuplicate(new DocumentId(self::DOC_B), new ContentHash(hash('sha256', 'original')), self::t1());
        $this->files->save($file);
        $this->entityManager->clear();

        $loaded = $this->files->ofId(new TrackedRemoteFileId(self::FILE_A));
        self::assertNotNull($loaded);
        self::assertSame(TrackedFileStatus::Duplicate, $loaded->status());
        self::assertSame(self::DOC_B, $loaded->duplicateOf()?->value);
        self::assertNull($loaded->documentId());
    }

    public function testSameRemoteFileIsTrackedOncePerMapping(): void
    {
        $this->persistAll(self::mapping());
        $this->files->save(self::tracked(self::FILE_A, '1DriveFileA'));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->files->save(self::tracked(self::FILE_B, '1DriveFileA'));
    }

    public function testDatabaseRequiresADocumentForTrackedFiles(): void
    {
        $this->persistAll(self::mapping(), self::tracked(self::FILE_A, '1DriveFileA'));

        $this->assertCheckViolation('chk_tracked_remote_files_tracked', fn () => $this->connection->executeStatement(
            "UPDATE tracked_remote_files SET status = 'tracked' WHERE id = :id",
            ['id' => self::FILE_A],
        ));
    }

    public function testRunRoundTrip(): void
    {
        $this->persistAll(self::mapping());
        $run = self::syncRun(trigger: SyncTrigger::Manual);
        $run->start(self::t1());
        $run->fail('Drive no responde', new SyncCounters(seen: 10, new: 4, changed: 3, unchanged: 1, removed: 1, skipped: 1, duplicates: 0), self::t1());
        $this->runs->save($run);
        $this->entityManager->clear();

        $loaded = $this->runs->ofId(new SyncRunId(self::RUN_1));

        self::assertNotNull($loaded);
        self::assertSame(SyncTrigger::Manual, $loaded->trigger());
        self::assertSame(self::UPLOADER, $loaded->requestedBy()?->value);
        self::assertSame(SyncRunStatus::Failed, $loaded->status());
        self::assertSame('Drive no responde', $loaded->error());
        self::assertEquals(new SyncCounters(10, 4, 3, 1, 1, 1, 0), $loaded->counters());
        self::assertEquals(self::t0(), $loaded->queuedAt());
        self::assertEquals(self::t1(), $loaded->startedAt());
        self::assertEquals(self::t1(), $loaded->finishedAt());
    }

    /**
     * D24: lo garantiza la base de datos aunque dos procesos lo intenten a
     * la vez.
     */
    public function testOnlyOneActiveRunPerMapping(): void
    {
        $this->persistAll(self::mapping());
        $this->runs->save(self::syncRun());

        $this->expectException(SyncAlreadyInProgress::class);
        $this->runs->save(self::syncRun(self::RUN_2));
    }

    public function testEachMappingHasItsOwnActiveRun(): void
    {
        $this->persistAll(self::mapping(), self::mapping(self::MAPPING_TECHNICAL, self::TECHNICAL, '1FolderTecnico'));
        $this->runs->save(self::syncRun());
        $this->runs->save(self::syncRun(self::RUN_2, self::MAPPING_TECHNICAL));
        $this->entityManager->clear();

        self::assertSame(self::RUN_1, $this->runs->activeOf(new FolderMappingId(self::MAPPING_COMMERCIAL))?->id()->value);
        self::assertSame(self::RUN_2, $this->runs->activeOf(new FolderMappingId(self::MAPPING_TECHNICAL))?->id()->value);
    }

    public function testANewRunCanBeQueuedOnceThePreviousOneFinished(): void
    {
        $this->persistAll(self::mapping());
        $first = self::syncRun();
        $first->start(self::t1());
        $first->succeed(SyncCounters::zero(), self::t1());
        $this->runs->save($first);
        $this->entityManager->clear();
        self::assertNull($this->runs->activeOf(new FolderMappingId(self::MAPPING_COMMERCIAL)));

        $this->runs->save(self::syncRun(self::RUN_2));
        $this->entityManager->clear();

        self::assertSame(self::RUN_2, $this->runs->activeOf(new FolderMappingId(self::MAPPING_COMMERCIAL))?->id()->value);
    }

    public function testDatabaseRequiresTheRequesterOnlyForManualRuns(): void
    {
        $this->persistAll(self::mapping());
        $this->runs->save(self::syncRun());

        $this->assertCheckViolation('chk_source_sync_runs_requester', fn () => $this->connection->executeStatement(
            "UPDATE source_sync_runs SET trigger_type = 'manual' WHERE id = :id",
            ['id' => self::RUN_1],
        ));
    }

    /**
     * Desvincular (D26): los archivos rastreados y el historial se van con
     * la vinculación; los documentos no.
     */
    public function testRemovingAMappingCascadesToItsFilesAndRuns(): void
    {
        $this->insertDocument(self::document(self::DOC_A, self::COMMERCIAL, 'contenido a'));
        $this->persistAll(self::mapping(), self::mapping(self::MAPPING_TECHNICAL, self::TECHNICAL, '1FolderTecnico'));
        $file = self::tracked(self::FILE_A, '1DriveFileA');
        $file->markImported(new DocumentId(self::DOC_A), new ContentHash(hash('sha256', 'contenido a')), self::t1());
        $this->persistAll($file, self::tracked(self::FILE_B, '1DriveFileB', mappingId: self::MAPPING_TECHNICAL), self::syncRun());

        $mapping = $this->mappings->ofId(new FolderMappingId(self::MAPPING_COMMERCIAL));
        self::assertNotNull($mapping);
        // Cargados en memoria antes de borrar: remove() debe separarlos.
        $this->files->ofMapping(new FolderMappingId(self::MAPPING_COMMERCIAL));
        $this->runs->activeOf(new FolderMappingId(self::MAPPING_COMMERCIAL));
        $this->mappings->remove($mapping);
        $this->entityManager->flush();

        self::assertSame(0, $this->fetchInt('SELECT count(*) FROM tracked_remote_files WHERE mapping_id = ?', self::MAPPING_COMMERCIAL));
        self::assertSame(0, $this->fetchInt('SELECT count(*) FROM source_sync_runs WHERE mapping_id = ?', self::MAPPING_COMMERCIAL));
        self::assertSame(1, $this->fetchInt('SELECT count(*) FROM tracked_remote_files WHERE mapping_id = ?', self::MAPPING_TECHNICAL));
        self::assertSame(1, $this->fetchInt('SELECT count(*) FROM documents WHERE id = ?', self::DOC_A));
    }

    public function testConnectionInUseCannotBeDeleted(): void
    {
        $this->persistAll(self::mapping());

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->connection->executeStatement('DELETE FROM source_connections WHERE id = ?', [self::CONNECTION]);
    }

    public function testExportFormatIsNotNeededToRestoreAFile(): void
    {
        $this->persistAll(self::mapping());
        $this->files->save(TrackedRemoteFile::discover(
            new TrackedRemoteFileId(self::FILE_A),
            new FolderMappingId(self::MAPPING_COMMERCIAL),
            self::remoteFile('1Sheet', 'Tarifas', 'application/vnd.google-apps.spreadsheet', null, DocumentFormat::Xlsx),
            new SyncRunId(self::RUN_1),
            self::t0(),
        ));
        $this->entityManager->clear();

        $loaded = $this->files->ofId(new TrackedRemoteFileId(self::FILE_A));
        self::assertSame(TrackedFileStatus::Pending, $loaded?->status());
        self::assertSame('revision:7', $loaded->remoteFingerprint()->value);
    }
}
