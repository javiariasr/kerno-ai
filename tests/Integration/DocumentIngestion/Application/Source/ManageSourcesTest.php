<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Command\DeleteDocument;
use App\DocumentIngestion\Application\Event\FolderLinked;
use App\DocumentIngestion\Application\Event\FolderMappingChanged;
use App\DocumentIngestion\Application\Event\FolderMappingSuspended;
use App\DocumentIngestion\Application\Event\FolderUnlinked;
use App\DocumentIngestion\Application\Event\RemoteDocumentRemoved;
use App\DocumentIngestion\Application\Event\SourceConnectionRegistered;
use App\DocumentIngestion\Application\Event\SourceConnectionVerified;
use App\DocumentIngestion\Application\Event\SourceSyncFailed;
use App\DocumentIngestion\Application\Source\AdoptMapping;
use App\DocumentIngestion\Application\Source\LinkFolder;
use App\DocumentIngestion\Application\Source\PauseMapping;
use App\DocumentIngestion\Application\Source\RegisterSourceConnection;
use App\DocumentIngestion\Application\Source\RequestSourceSync;
use App\DocumentIngestion\Application\Source\ResumeMapping;
use App\DocumentIngestion\Application\Source\SyncDueMappings;
use App\DocumentIngestion\Application\Source\UnlinkFolder;
use App\DocumentIngestion\Application\Source\VerifySourceConnection;
use App\DocumentIngestion\Domain\Document\Exception\DocumentManagedAtSource;
use App\DocumentIngestion\Domain\Source\Exception\FolderAlreadyLinked;
use App\DocumentIngestion\Domain\Source\Exception\FolderMappingNotFound;
use App\DocumentIngestion\Domain\Source\Exception\InactiveSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\SyncAlreadyInProgress;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final class ManageSourcesTest extends SourceApplicationTestCase
{
    private const string OTHER_CONNECTION = '019b2000-0000-7000-8000-0000000000c2';
    private const string OTHER_MAPPING = '019b2000-0000-7000-8000-0000000000e2';

    public function testTheConnectionIsRegisteredWithEncryptedCredentialsOnly(): void
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM source_connections WHERE id = ?', [self::CONNECTION]);

        self::assertIsArray($row);
        self::assertSame(self::ENCRYPTED, $row['encrypted_credentials']);
        self::assertSame('active', $row['status']);
        self::assertSame(self::ADMIN_USER, $row['created_by']);
    }

    public function testOnlyAnAdminRegistersAConnection(): void
    {
        $this->expectException(AccessDenied::class);
        $this->dispatch(new RegisterSourceConnection($this->contextOf(self::COMMERCIAL_MANAGER), self::OTHER_CONNECTION, 'google_drive', 'Otro', self::ENCRYPTED, 'otra@kerno.iam.gserviceaccount.com'));
    }

    public function testRejectedCredentialsAreNotSaved(): void
    {
        $this->remote->rejectCredentials(RemoteAccessDenied::because('invalid_grant'));

        try {
            $this->dispatch(new RegisterSourceConnection($this->contextOf(self::ADMIN_USER), self::OTHER_CONNECTION, 'google_drive', 'Otro', self::ENCRYPTED, 'otra@kerno.iam.gserviceaccount.com'));
            self::fail('Se esperaba RemoteAccessDenied.');
        } catch (RemoteAccessDenied) {
        }

        self::assertSame(0, $this->countRows('SELECT count(*) FROM source_connections WHERE id = ?', self::OTHER_CONNECTION));
        self::assertSame([], $this->events->ofType(SourceConnectionRegistered::class));
    }

    public function testRegistrationPublishesAnEventWithoutCredentials(): void
    {
        $this->dispatch(new RegisterSourceConnection($this->contextOf(self::ADMIN_USER), self::OTHER_CONNECTION, 'google_drive', 'Otro', self::ENCRYPTED, 'otra@kerno.iam.gserviceaccount.com'));

        $event = $this->events->single(SourceConnectionRegistered::class);
        self::assertSame('otra@kerno.iam.gserviceaccount.com', $event->principalEmail);
        self::assertStringNotContainsString(self::ENCRYPTED, serialize(get_object_vars($event)));
    }

    public function testVerificationMarksRejectedCredentialsAsInvalidAndBlocksNewLinks(): void
    {
        $this->remote->rejectCredentials(RemoteAccessDenied::because('Google rechazó las credenciales: invalid_grant'));
        $this->dispatch(new VerifySourceConnection($this->contextOf(self::ADMIN_USER), self::CONNECTION));

        self::assertSame('invalid', $this->connection->fetchOne('SELECT status FROM source_connections WHERE id = ?', [self::CONNECTION]));
        self::assertSame('invalid', $this->events->single(SourceConnectionVerified::class)->status);

        $this->remote->rejectCredentials(null);
        $this->remote->addFolder('1OtraCarpeta', 'Otra');
        try {
            $this->dispatch(new LinkFolder($this->contextOf(self::COMMERCIAL_MANAGER), self::OTHER_MAPPING, self::CONNECTION, self::COMMERCIAL, '1OtraCarpeta'));
            self::fail('Se esperaba InactiveSourceConnection.');
        } catch (InactiveSourceConnection) {
        }

        $this->dispatch(new VerifySourceConnection($this->contextOf(self::ADMIN_USER), self::CONNECTION));
        self::assertSame('active', $this->connection->fetchOne('SELECT status FROM source_connections WHERE id = ?', [self::CONNECTION]));
    }

    public function testLinkingMakesTheManagerTheOwner(): void
    {
        $mapping = $this->mapping();

        self::assertSame(self::COMMERCIAL, $mapping['department_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $mapping['owner_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $mapping['linked_by']);
        self::assertSame('Comercial - Ofertas', $mapping['remote_folder_name']);
        self::assertSame('active', $mapping['status']);
    }

    public function testLinkingPublishesAnEvent(): void
    {
        $this->remote->addFolder('1OtraCarpeta', 'Licitaciones');

        $this->dispatch(new LinkFolder($this->contextOf(self::COMMERCIAL_MANAGER), self::OTHER_MAPPING, self::CONNECTION, self::COMMERCIAL, '1OtraCarpeta'));

        $event = $this->events->single(FolderLinked::class);
        self::assertSame('Licitaciones', $event->remoteFolderName);
        self::assertSame(self::COMMERCIAL, $event->departmentId);
    }

    public function testAFolderTheServiceAccountCannotSeeIsNotLinked(): void
    {
        $this->expectException(RemoteAccessDenied::class);
        $this->dispatch(new LinkFolder($this->contextOf(self::COMMERCIAL_MANAGER), self::OTHER_MAPPING, self::CONNECTION, self::COMMERCIAL, '1NoCompartida'));
    }

    public function testTheSameFolderIsNotLinkedTwiceToTheSameDepartment(): void
    {
        $this->expectException(FolderAlreadyLinked::class);
        $this->dispatch(new LinkFolder($this->contextOf(self::OTHER_COMMERCIAL_MANAGER), self::OTHER_MAPPING, self::CONNECTION, self::COMMERCIAL, self::FOLDER));
    }

    public function testTheSameFolderCanBeLinkedToAnotherDepartment(): void
    {
        $this->dispatch(new LinkFolder($this->contextOf(self::TECHNICAL_MANAGER), self::OTHER_MAPPING, self::CONNECTION, self::TECHNICAL, self::FOLDER));

        self::assertSame(2, $this->countRows('SELECT count(*) FROM folder_department_mappings'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unauthorizedLinks(): iterable
    {
        yield 'empleado de su departamento' => [self::COMMERCIAL_EMPLOYEE, self::COMMERCIAL];
        yield 'responsable de otro departamento' => [self::TECHNICAL_MANAGER, self::COMMERCIAL];
        yield 'administrador sin el departamento' => [self::ADMIN_USER, self::COMMERCIAL];
    }

    #[DataProvider('unauthorizedLinks')]
    public function testOnlyAManagerOfTheDepartmentLinksAFolder(string $actor, string $department): void
    {
        $this->remote->addFolder('1OtraCarpeta', 'Otra');

        $this->expectException(AccessDenied::class);
        $this->dispatch(new LinkFolder($this->contextOf($actor), self::OTHER_MAPPING, self::CONNECTION, $department, '1OtraCarpeta'));
    }

    public function testAMappingOfAnotherDepartmentDoesNotExistForItsManagers(): void
    {
        foreach ([new PauseMapping($this->contextOf(self::TECHNICAL_MANAGER), self::MAPPING), new UnlinkFolder($this->contextOf(self::TECHNICAL_MANAGER), self::MAPPING), new AdoptMapping($this->contextOf(self::TECHNICAL_MANAGER), self::MAPPING)] as $command) {
            try {
                $this->dispatch($command);
                self::fail('Se esperaba FolderMappingNotFound para '.$command::class);
            } catch (FolderMappingNotFound) {
            }
        }

        $this->expectException(FolderMappingNotFound::class);
        $this->dispatch(new RequestSourceSync(self::MAPPING, '019b2000-0000-7000-8000-0000000000f9', 'manual', $this->contextOf(self::TECHNICAL_MANAGER)));
    }

    public function testAnEmployeeCannotManageMappings(): void
    {
        $this->expectException(AccessDenied::class);
        $this->dispatch(new PauseMapping($this->contextOf(self::COMMERCIAL_EMPLOYEE), self::MAPPING));
    }

    public function testAPausedMappingKeepsItsDocumentsAndIsNotSynced(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->sync();

        $this->dispatch(new PauseMapping($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));

        self::assertSame('paused', $this->mapping()['status']);
        self::assertNotNull($this->documentOf('1Oferta'));
        self::assertSame(FolderMappingChanged::PAUSED, $this->events->single(FolderMappingChanged::class)->change);
        try {
            $this->requestSync();
            self::fail('Se esperaba InvalidSourceTransition.');
        } catch (InvalidSourceTransition) {
        }

        $this->dispatch(new ResumeMapping($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));
        self::assertSame('active', $this->mapping()['status']);
    }

    public function testAPendingImportWaitsWhileTheMappingIsPaused(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->requestSync();
        $this->runPendingSyncs();

        $this->dispatch(new PauseMapping($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));
        $this->runPendingImports();

        self::assertSame('pending', $this->trackedStatus('1Oferta'));
        self::assertSame([], $this->remote->downloads);
    }

    /**
     * D13: si el propietario se desactiva, la vinculación se suspende y no
     * se sincroniza en su nombre. Otro responsable la asume.
     */
    public function testARevokedOwnerSuspendsTheMappingUntilAnotherManagerAdoptsIt(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->dispatch(new DeactivateUser($this->contextOf(self::ADMIN_USER), self::COMMERCIAL_MANAGER));

        $runId = $this->sync();

        $mapping = $this->mapping();
        self::assertSame('suspended', $mapping['status']);
        self::assertSame('owner_not_authorized', $mapping['suspension_reason']);
        self::assertSame('failed', $this->syncRun($runId)['status']);
        self::assertSame([], $this->remote->downloads);
        self::assertNull($this->tracked('1Oferta'));
        $suspended = $this->events->single(FolderMappingSuspended::class);
        self::assertSame(self::COMMERCIAL_MANAGER, $suspended->ownerId);
        self::assertNull($this->events->single(SourceSyncFailed::class)->actor);

        try {
            $this->dispatch(new ResumeMapping($this->contextOf(self::OTHER_COMMERCIAL_MANAGER), self::MAPPING));
            self::fail('Una vinculación suspendida no se reanuda.');
        } catch (InvalidSourceTransition) {
        }

        $this->dispatch(new AdoptMapping($this->contextOf(self::OTHER_COMMERCIAL_MANAGER), self::MAPPING));
        $adopted = $this->events->ofType(FolderMappingChanged::class);
        self::assertSame(FolderMappingChanged::ADOPTED, $adopted[0]->change);
        self::assertSame(self::COMMERCIAL_MANAGER, $adopted[0]->previousOwnerId);
        self::assertSame('active', $this->mapping()['status']);
        self::assertSame(self::OTHER_COMMERCIAL_MANAGER, $this->mapping()['owner_id']);

        $this->sync();
        self::assertSame(self::OTHER_COMMERCIAL_MANAGER, $this->documentOf('1Oferta')['uploaded_by'] ?? null);
    }

    public function testAnOwnerMovedToAnotherDepartmentAlsoSuspendsTheMapping(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->requestSync();
        $this->runPendingSyncs();

        $this->dispatch(new ReassignUserDepartments($this->contextOf(self::ADMIN_USER), self::COMMERCIAL_MANAGER, [self::TECHNICAL]));
        $this->runPendingImports();

        self::assertSame('suspended', $this->mapping()['status']);
        self::assertSame('pending', $this->trackedStatus('1Oferta'));
        self::assertNull($this->documentOf('1Oferta'));
    }

    public function testUnlinkingRemovesTrackedFilesDocumentsChunksAndFiles(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->put('1Tarifas', 'Tarifas.pdf', self::pdf('tarifas'));
        $this->put('1Copia', 'Copia.pdf', self::pdf('tarifas'));
        $this->sync();
        $documentIds = [$this->documentIdOf('1Oferta'), $this->documentIdOf('1Tarifas')];
        foreach ($this->queue->messages as $message) {
            $this->process($message);
        }
        self::assertGreaterThan(0, $this->chunkCount($documentIds[0]));
        $this->events->clear();

        $this->dispatch(new UnlinkFolder($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));

        self::assertSame(0, $this->countRows('SELECT count(*) FROM folder_department_mappings WHERE id = ?', self::MAPPING));
        self::assertSame(0, $this->countRows('SELECT count(*) FROM tracked_remote_files'));
        self::assertSame(0, $this->countRows('SELECT count(*) FROM source_sync_runs'));
        foreach ($documentIds as $documentId) {
            self::assertSame('deleted', $this->connection->fetchOne('SELECT status FROM documents WHERE id = ?', [$documentId]));
            self::assertSame(0, $this->chunkCount($documentId));
            self::assertFalse($this->storage->exists(self::originalKey($documentId)));
        }

        $unlinked = $this->events->single(FolderUnlinked::class);
        self::assertSame(2, $unlinked->removedDocumentCount);
        $removed = $this->events->ofType(RemoteDocumentRemoved::class);
        self::assertCount(2, $removed);
        self::assertSame(RemoteDocumentRemoved::UNLINKED, $removed[0]->reason);
        self::assertSame(self::COMMERCIAL_MANAGER, $removed[0]->actor?->userId);
    }

    public function testUnlinkingKeepsDocumentsUploadedByHand(): void
    {
        $this->upload(self::pdf('subida a mano'));
        $this->put('1Igual', 'Igual.pdf', self::pdf('subida a mano'));
        $this->sync();

        $this->dispatch(new UnlinkFolder($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));

        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM documents WHERE id = ?', [self::DOCUMENT]));
    }

    public function testOnlyOneSyncIsActivePerMappingAndAStaleOneIsAbandoned(): void
    {
        $first = $this->requestSync();
        try {
            $this->requestSync();
            self::fail('Se esperaba SyncAlreadyInProgress.');
        } catch (SyncAlreadyInProgress) {
        }
        try {
            $this->dispatch(new UnlinkFolder($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));
            self::fail('No se desvincula con una sincronización en curso.');
        } catch (SyncAlreadyInProgress) {
        }

        Clock::get()->sleep(2 * 3600);
        $second = $this->requestSync();

        $abandoned = $this->syncRun($first);
        self::assertSame('failed', $abandoned['status']);
        self::assertStringContainsString('abandonada', (string) $abandoned['error']);
        self::assertSame('queued', $this->syncRun($second)['status']);
        self::assertCount(1, $this->events->ofType(SourceSyncFailed::class));

        // El mensaje de la ejecución abandonada ya no hace nada.
        $this->handle(array_shift($this->syncQueue->syncs) ?? throw new \LogicException(), 'async_source_sync');
        self::assertSame('failed', $this->syncRun($first)['status']);
    }

    public function testAManualSyncRecordsWhoRequestedIt(): void
    {
        $runId = '019b2000-0000-7000-8000-0000000000f8';

        $this->dispatch(new RequestSourceSync(self::MAPPING, $runId, 'manual', $this->contextOf(self::OTHER_COMMERCIAL_MANAGER)));

        $run = $this->syncRun($runId);
        self::assertSame('manual', $run['trigger_type']);
        self::assertSame(self::OTHER_COMMERCIAL_MANAGER, $run['requested_by']);
    }

    public function testSyncDueMappingsQueuesOnlyActiveMappingsThatAreDue(): void
    {
        $this->remote->addFolder('1Tecnica', 'Técnica');
        $this->dispatch(new LinkFolder($this->contextOf(self::TECHNICAL_MANAGER), self::OTHER_MAPPING, self::CONNECTION, self::TECHNICAL, '1Tecnica'));
        $this->dispatch(new PauseMapping($this->contextOf(self::TECHNICAL_MANAGER), self::OTHER_MAPPING));

        self::assertSame([self::MAPPING], $this->syncDue(3600));
        $this->runPendingSyncs();

        self::assertSame([], $this->syncDue(3600), 'sincronizada hace menos de una hora');
        Clock::get()->sleep(3600);
        self::assertSame([self::MAPPING], $this->syncDue(3600));
        self::assertSame([], $this->syncDue(0), 'ya tiene una en cola');
    }

    /**
     * @return list<string>
     */
    private function syncDue(int $minIntervalSeconds): array
    {
        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);
        $envelope = $bus->dispatch(new SyncDueMappings('scheduled', $minIntervalSeconds), [new ReceivedStamp('async_source_sync')]);
        $result = $envelope->last(HandledStamp::class)?->getResult();
        self::assertIsArray($result);

        /** @var list<string> $result */
        return $result;
    }

    /**
     * D25: un documento importado se gestiona desde su carpeta. Borrarlo a
     * mano lo volvería a importar en la siguiente sincronización.
     */
    public function testADocumentImportedFromDriveCannotBeDeletedByHand(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->sync();
        $documentId = $this->documentIdOf('1Oferta');

        try {
            $this->dispatch(new DeleteDocument($this->contextOf(self::COMMERCIAL_MANAGER), $documentId));
            self::fail('Se esperaba DocumentManagedAtSource.');
        } catch (DocumentManagedAtSource $e) {
            self::assertStringContainsString('carpeta vinculada', $e->getMessage());
        }

        self::assertSame('pending', $this->documentOf('1Oferta')['status'] ?? null);
        self::assertSame('tracked', $this->trackedStatus('1Oferta'));
    }

}
