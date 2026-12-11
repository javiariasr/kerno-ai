<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Persistence;

use App\DocumentIngestion\Application\Query\Source\TrackedFileCounts;
use App\DocumentIngestion\Domain\Document\ContentHash;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Source\ConnectionStatus;
use App\DocumentIngestion\Domain\Source\MappingStatus;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Domain\Source\SyncCounters;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use App\DocumentIngestion\Infrastructure\Persistence\Dbal\DbalFolderMappingReadModel;
use App\DocumentIngestion\Infrastructure\Persistence\Dbal\DbalSourceConnectionReadModel;
use App\IdentityAccess\Domain\User\Role;

final class DbalSourceReadModelsTest extends SourcePersistenceTestCase
{
    private const string DOC_A = '019b1000-0000-7000-8000-00000000a001';

    private DbalFolderMappingReadModel $mappings;
    private DbalSourceConnectionReadModel $connections;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mappings = new DbalFolderMappingReadModel($this->connection);
        $this->connections = new DbalSourceConnectionReadModel($this->connection);

        // Comercial: una ejecución terminada y otra en curso, y archivos en
        // varios estados. Técnico: una vinculación sin ejecuciones.
        $this->insertDocument(self::document(self::DOC_A, self::COMMERCIAL, 'contenido a'));
        $finished = self::syncRun();
        $finished->start(self::t0());
        $finished->succeed(new SyncCounters(seen: 4, new: 4), self::t0()->modify('+2 minutes'));
        $commercial = self::mapping();
        $commercial->recordSyncResult($finished);
        $running = self::syncRun(self::RUN_2, trigger: SyncTrigger::Manual);
        $running->start(self::t1());

        $imported = self::tracked('019b1000-0000-7000-8000-00000000f0a1', '1A', 'Alfa.pdf');
        $imported->markImported(new DocumentId(self::DOC_A), new ContentHash(hash('sha256', 'contenido a')), self::t0());
        $failed = self::tracked('019b1000-0000-7000-8000-00000000f0a4', '1D', 'Delta.pdf');
        $failed->markImportFailed('Drive devolvió 500', self::t0());

        $this->persistAll(
            $commercial,
            self::mapping(self::MAPPING_TECHNICAL, self::TECHNICAL, '1FolderTecnico', '03_Tecnico', self::TECHNICIAN),
        );
        $this->persistAll(
            $finished,
            $imported,
            self::tracked('019b1000-0000-7000-8000-00000000f0a2', '1B', 'Beta.pdf'),
            self::tracked('019b1000-0000-7000-8000-00000000f0a3', '1C', 'Gamma.png', mimeType: 'image/png'),
            $failed,
            self::tracked('019b1000-0000-7000-8000-00000000f0b1', '1T', 'Manual.pdf', self::MAPPING_TECHNICAL),
        );
        $this->persistAll($running);
    }

    public function testListOnlyShowsMappingsOfAuthorizedDepartments(): void
    {
        $commercialOnly = $this->mappings->list(self::context([self::COMMERCIAL]));
        self::assertSame([self::MAPPING_COMMERCIAL], array_map(static fn ($m) => $m->id, $commercialOnly));

        $both = $this->mappings->list(self::context([self::COMMERCIAL, self::TECHNICAL]));
        self::assertSame([self::MAPPING_COMMERCIAL, self::MAPPING_TECHNICAL], array_map(static fn ($m) => $m->id, $both));

        self::assertSame([], $this->mappings->list(self::context([])));
        $admin = $this->mappings->list(self::context([self::TECHNICAL], Role::Admin));
        self::assertSame([self::MAPPING_TECHNICAL], array_map(static fn ($m) => $m->id, $admin), 'ROLE_ADMIN no amplía el alcance');
    }

    public function testMappingViewCarriesItsLatestRunAndFileCounts(): void
    {
        $view = $this->mappings->byId(self::context([self::COMMERCIAL]), self::MAPPING_COMMERCIAL);

        self::assertNotNull($view);
        self::assertSame('Drive de la empresa', $view->connectionName);
        self::assertSame(SourceProvider::GoogleDrive, $view->provider);
        self::assertSame(self::SERVICE_ACCOUNT, $view->principalEmail);
        self::assertSame('1FolderComercial', $view->remoteFolderId);
        self::assertSame('02_Comercial', $view->remoteFolderName);
        self::assertSame('COMERCIAL', $view->departmentCode);
        self::assertSame('Comercial', $view->departmentName);
        self::assertSame(self::UPLOADER, $view->ownerId);
        self::assertSame('Usuario de prueba', $view->ownerName);
        self::assertSame(MappingStatus::Active, $view->status);
        self::assertSame(SyncRunStatus::Succeeded, $view->lastSyncStatus);
        self::assertEquals(self::t0()->modify('+2 minutes'), $view->lastSyncedAt);

        self::assertNotNull($view->latestRun);
        self::assertSame(self::RUN_2, $view->latestRun->id, 'la más reciente, aunque esté en curso');
        self::assertSame(SyncTrigger::Manual, $view->latestRun->trigger);
        self::assertSame(self::UPLOADER, $view->latestRun->requestedBy);
        self::assertSame('Usuario de prueba', $view->latestRun->requesterName);
        self::assertTrue($view->isSyncing());

        self::assertEquals(new TrackedFileCounts(pending: 1, tracked: 1, duplicate: 0, skipped: 1, failed: 1), $view->files);
        self::assertSame(4, $view->files->total());
    }

    public function testMappingWithoutRunsHasNoLatestRun(): void
    {
        $view = $this->mappings->byId(self::context([self::TECHNICAL]), self::MAPPING_TECHNICAL);

        self::assertNotNull($view);
        self::assertNull($view->latestRun);
        self::assertFalse($view->isSyncing());
        self::assertSame(1, $view->files->pending);
        self::assertSame(self::TECHNICIAN, $view->ownerId);
    }

    public function testMappingOfAnotherDepartmentIsNotFound(): void
    {
        self::assertNull($this->mappings->byId(self::context([self::TECHNICAL]), self::MAPPING_COMMERCIAL));
        self::assertNull($this->mappings->byId(self::context([self::COMMERCIAL]), 'no-es-un-uuid'));
        self::assertSame([], $this->mappings->runs(self::context([self::TECHNICAL]), self::MAPPING_COMMERCIAL));
        self::assertSame(0, $this->mappings->trackedFiles(self::context([self::TECHNICAL]), self::MAPPING_COMMERCIAL)->total);
    }

    public function testRunsAreListedNewestFirst(): void
    {
        $runs = $this->mappings->runs(self::context([self::COMMERCIAL]), self::MAPPING_COMMERCIAL);

        self::assertSame([self::RUN_2, self::RUN_1], array_map(static fn ($r) => $r->id, $runs));
        self::assertSame(SyncRunStatus::Succeeded, $runs[1]->status);
        self::assertEquals(new SyncCounters(seen: 4, new: 4), $runs[1]->counters);
        self::assertNull($runs[1]->requestedBy);
        self::assertSame([self::RUN_2], array_map(static fn ($r) => $r->id, $this->mappings->runs(self::context([self::COMMERCIAL]), self::MAPPING_COMMERCIAL, 1)));
    }

    public function testTrackedFilesArePagedAndFilteredByStatus(): void
    {
        $page = $this->mappings->trackedFiles(self::context([self::COMMERCIAL]), self::MAPPING_COMMERCIAL, perPage: 3);
        self::assertSame(4, $page->total);
        self::assertSame(2, $page->pageCount());
        self::assertSame(['Alfa.pdf', 'Beta.pdf', 'Delta.pdf'], array_map(static fn ($f) => $f->remoteName, $page->items));

        $second = $this->mappings->trackedFiles(self::context([self::COMMERCIAL]), self::MAPPING_COMMERCIAL, page: 2, perPage: 3);
        self::assertSame(['Gamma.png'], array_map(static fn ($f) => $f->remoteName, $second->items));
        self::assertSame(TrackedFileStatus::SkippedUnsupported, $second->items[0]->status);
        self::assertNotNull($second->items[0]->detail);

        $failed = $this->mappings->trackedFiles(self::context([self::COMMERCIAL]), self::MAPPING_COMMERCIAL, [TrackedFileStatus::ImportFailed]);
        self::assertSame(1, $failed->total);
        self::assertSame('Drive devolvió 500', $failed->items[0]->detail);

        $issues = $this->mappings->trackedFiles(self::context([self::COMMERCIAL]), self::MAPPING_COMMERCIAL, [TrackedFileStatus::ImportFailed, TrackedFileStatus::SkippedUnsupported]);
        self::assertSame(['Delta.pdf', 'Gamma.png'], array_map(static fn ($f) => $f->remoteName, $issues->items));

        $tracked = $this->mappings->trackedFiles(self::context([self::COMMERCIAL]), self::MAPPING_COMMERCIAL, [TrackedFileStatus::Tracked]);
        self::assertSame(self::DOC_A, $tracked->items[0]->documentId);
        self::assertSame(2048, $tracked->items[0]->remoteSizeBytes);
    }

    public function testConnectionsAreListedWithoutCredentials(): void
    {
        $connections = $this->connections->list();

        self::assertCount(1, $connections);
        $view = $connections[0];
        self::assertSame(self::CONNECTION, $view->id);
        self::assertSame(SourceProvider::GoogleDrive, $view->provider);
        self::assertSame(self::SERVICE_ACCOUNT, $view->principalEmail);
        self::assertSame(ConnectionStatus::Active, $view->status);
        self::assertSame('Usuario de prueba', $view->creatorName);
        self::assertSame(2, $view->mappingCount);
        self::assertStringNotContainsString(self::CIPHERTEXT, serialize($view));

        self::assertSame(self::CONNECTION, $this->connections->byId(strtoupper(self::CONNECTION))?->id);
        self::assertNull($this->connections->byId('019b1000-0000-7000-8000-0000000000c9'));
        self::assertNull($this->connections->byId('no-es-un-uuid'));
    }
}
