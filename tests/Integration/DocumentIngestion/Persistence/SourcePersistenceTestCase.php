<?php

declare(strict_types=1);

namespace App\Tests\Integration\DocumentIngestion\Persistence;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Source\EncryptedCredentials;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFingerprint;
use App\DocumentIngestion\Domain\Source\RemoteFolder;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Domain\Source\SourceSyncRun;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFile;
use App\DocumentIngestion\Domain\Source\TrackedRemoteFileId;
use App\IdentityAccess\Domain\Department\Department;
use App\IdentityAccess\Domain\Department\DepartmentId;

/**
 * Además de los dos departamentos y el usuario de DocumentPersistenceTestCase
 * (que pertenece a ambos), una conexión de Google Drive y un técnico que
 * solo pertenece al departamento técnico.
 */
abstract class SourcePersistenceTestCase extends DocumentPersistenceTestCase
{
    protected const string TECHNICIAN = '019b1000-0000-7000-8000-0000000000b2';
    protected const string CONNECTION = '019b1000-0000-7000-8000-0000000000c1';
    protected const string MAPPING_COMMERCIAL = '019b1000-0000-7000-8000-0000000000e1';
    protected const string MAPPING_TECHNICAL = '019b1000-0000-7000-8000-0000000000e2';
    protected const string RUN_1 = '019b1000-0000-7000-8000-0000000000f1';
    protected const string RUN_2 = '019b1000-0000-7000-8000-0000000000f2';
    protected const string SERVICE_ACCOUNT = 'kerno-sync@kerno-ai.iam.gserviceaccount.com';
    protected const string CIPHERTEXT = 'v1:c2VjcmV0by1jaWZyYWRvLWRlLXBydWViYQ==';

    protected function setUp(): void
    {
        parent::setUp();

        $technical = $this->entityManager->find(Department::class, new DepartmentId(self::TECHNICAL));
        \assert(null !== $technical);
        $this->entityManager->persist(self::user(self::TECHNICIAN, 'tecnico@empresa.es', [$technical]));
        $this->entityManager->persist(self::connection());
        $this->flushAndClear();
    }

    protected static function connection(string $id = self::CONNECTION, string $email = self::SERVICE_ACCOUNT): SourceConnection
    {
        return SourceConnection::register(
            new SourceConnectionId($id),
            SourceProvider::GoogleDrive,
            'Drive de la empresa',
            new EncryptedCredentials(self::CIPHERTEXT),
            $email,
            new SourceUserId(self::UPLOADER),
            self::t0(),
        );
    }

    protected static function mapping(string $id = self::MAPPING_COMMERCIAL, string $departmentId = self::COMMERCIAL, string $folderId = '1FolderComercial', string $folderName = '02_Comercial', string $owner = self::UPLOADER): FolderDepartmentMapping
    {
        return FolderDepartmentMapping::link(
            new FolderMappingId($id),
            new SourceConnectionId(self::CONNECTION),
            new RemoteFolder(new RemoteId($folderId), $folderName),
            new OwningDepartmentId($departmentId),
            new SourceUserId($owner),
            self::t0(),
        );
    }

    protected static function syncRun(string $id = self::RUN_1, string $mappingId = self::MAPPING_COMMERCIAL, SyncTrigger $trigger = SyncTrigger::Scheduled): SourceSyncRun
    {
        return SourceSyncRun::queue(
            new SyncRunId($id),
            new FolderMappingId($mappingId),
            $trigger,
            $trigger->requiresRequester() ? new SourceUserId(self::UPLOADER) : null,
            self::t0(),
        );
    }

    protected static function tracked(string $id, string $externalId, string $name = 'Tarifas.pdf', string $mappingId = self::MAPPING_COMMERCIAL, string $mimeType = 'application/pdf', ?int $size = 2048): TrackedRemoteFile
    {
        return TrackedRemoteFile::discover(
            new TrackedRemoteFileId($id),
            new FolderMappingId($mappingId),
            self::remoteFile($externalId, $name, $mimeType, $size),
            new SyncRunId(self::RUN_1),
            self::t0(),
        );
    }

    protected static function remoteFile(string $externalId, string $name = 'Tarifas.pdf', string $mimeType = 'application/pdf', ?int $size = 2048, ?DocumentFormat $exportFormat = null): RemoteFile
    {
        return new RemoteFile(
            new RemoteId($externalId),
            new FileName($name),
            $mimeType,
            $size,
            null === $exportFormat ? RemoteFingerprint::md5(md5($externalId.$name)) : RemoteFingerprint::revision('7'),
            self::t0(),
            $exportFormat,
        );
    }

    protected function persistAll(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->flushAndClear();
    }
}
