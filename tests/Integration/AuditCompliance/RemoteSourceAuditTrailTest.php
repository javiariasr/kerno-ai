<?php

declare(strict_types=1);

namespace App\Tests\Integration\AuditCompliance;

use App\DocumentIngestion\Application\Source\AdoptMapping;
use App\DocumentIngestion\Application\Source\PauseMapping;
use App\DocumentIngestion\Application\Source\ResumeMapping;
use App\DocumentIngestion\Application\Source\UnlinkFolder;
use App\DocumentIngestion\Application\Source\VerifySourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\IdentityAccess\Application\User\Command\DeactivateUser;
use App\Tests\Integration\DocumentIngestion\Application\Source\SourceApplicationTestCase;

/**
 * Cada evento de las fuentes remotas (Hito 2B) deja su fila exacta en
 * audit_logs, y ninguna fila contiene credenciales, claves ni tokens.
 */
final class RemoteSourceAuditTrailTest extends SourceApplicationTestCase
{
    private const string PRINCIPAL = 'kerno-sync@kerno.iam.gserviceaccount.com';
    private const string TOKEN = 'ya29.a0AfB_token-de-acceso-filtrado';
    // Longitud de un cifrado real: nonce (24) + MAC (16) + JSON, en base64.
    private const string CIPHERTEXT = 'v1:q0Rk1d6m3W9yVb8nT2xP4sL7cF1hJ5gK0aZ3eU6iO9pQ2rS5tY8wX1vB4nM7kH0jG3fD6sA9lC==';
    private const string PRIVATE_KEY = "-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASC\n-----END PRIVATE KEY-----";

    public function testRegisteringAConnectionIsAuditedAsTheAdmin(): void
    {
        $row = AuditLogRows::single($this->connection, 'SOURCE_CONNECTION_REGISTERED');

        self::assertSame(self::CONNECTION, $row['resource_id']);
        self::assertSame(self::ADMIN_USER, $row['user_id']);
        self::assertSame('admin.kerno@empresa.es', $row['user_email']);
        self::assertSame([], $row['department_ids_snapshot']);
        self::assertSame([
            'name' => 'Drive de la empresa',
            'principal_email' => self::PRINCIPAL,
            'provider' => 'google_drive',
        ], self::sorted($row['metadata']));
    }

    public function testAFailedVerificationIsAuditedWithTheErrorRedacted(): void
    {
        $this->remote->rejectCredentials(RemoteAccessDenied::because('invalid_grant con Authorization: Bearer '.self::TOKEN));

        $this->dispatch(new VerifySourceConnection($this->contextOf(self::ADMIN_USER), self::CONNECTION));

        $row = AuditLogRows::single($this->connection, 'SOURCE_CONNECTION_VERIFIED');
        self::assertSame(self::CONNECTION, $row['resource_id']);
        self::assertSame(self::ADMIN_USER, $row['user_id']);
        self::assertSame('invalid', $row['metadata']['status']);
        self::assertIsString($row['metadata']['error']);
        self::assertStringContainsString('invalid_grant', $row['metadata']['error']);
        self::assertStringNotContainsString(self::TOKEN, $row['metadata']['error']);
    }

    public function testASuccessfulVerificationIsAuditedWithoutError(): void
    {
        $this->dispatch(new VerifySourceConnection($this->contextOf(self::ADMIN_USER), self::CONNECTION));

        $row = AuditLogRows::single($this->connection, 'SOURCE_CONNECTION_VERIFIED');
        self::assertSame(['error' => null, 'status' => 'active'], self::sorted($row['metadata']));
    }

    public function testLinkingAFolderIsAuditedAsTheManager(): void
    {
        $row = AuditLogRows::single($this->connection, 'SOURCE_FOLDER_LINKED');

        self::assertSame(self::MAPPING, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame([self::COMMERCIAL], $row['department_ids_snapshot']);
        self::assertSame([
            'connection_id' => self::CONNECTION,
            'department_id' => self::COMMERCIAL,
            'remote_folder_id' => self::FOLDER,
            'remote_folder_name' => 'Comercial - Ofertas',
        ], self::sorted($row['metadata']));
    }

    public function testPauseAndResumeAreAuditedAsMappingChanges(): void
    {
        $this->dispatch(new PauseMapping($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));
        $this->dispatch(new ResumeMapping($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));

        $rows = AuditLogRows::all($this->connection, 'SOURCE_MAPPING_CHANGED');
        self::assertCount(2, $rows);
        self::assertSame(self::MAPPING, $rows[0]['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $rows[0]['user_id']);
        self::assertSame([
            'change' => 'paused',
            'department_id' => self::COMMERCIAL,
            'owner_id' => self::COMMERCIAL_MANAGER,
            'previous_owner_id' => null,
            'status' => 'paused',
        ], self::sorted($rows[0]['metadata']));
        self::assertSame('resumed', $rows[1]['metadata']['change']);
        self::assertSame('active', $rows[1]['metadata']['status']);
    }

    /**
     * La suspensión es una acción de sistema: el propietario ya no tiene
     * contexto válido. Después, quien la adopta queda como actor.
     */
    public function testSuspensionIsASystemEntryAndAdoptionNamesTheNewOwner(): void
    {
        $this->dispatch(new DeactivateUser($this->contextOf(self::ADMIN_USER), self::COMMERCIAL_MANAGER));
        $runId = $this->sync();

        $suspended = AuditLogRows::single($this->connection, 'SOURCE_MAPPING_SUSPENDED');
        self::assertSame(self::MAPPING, $suspended['resource_id']);
        self::assertNull($suspended['user_id']);
        self::assertNull($suspended['user_email']);
        self::assertSame([
            'department_id' => self::COMMERCIAL,
            'owner_id' => self::COMMERCIAL_MANAGER,
            'reason' => 'owner_not_authorized',
            'sync_run_id' => $runId,
            'trigger' => 'cli',
        ], self::sorted($suspended['metadata']));

        $failed = AuditLogRows::single($this->connection, 'SOURCE_SYNC_FAILED');
        self::assertSame($runId, $failed['resource_id']);
        self::assertNull($failed['user_id']);

        $this->dispatch(new AdoptMapping($this->contextOf(self::OTHER_COMMERCIAL_MANAGER), self::MAPPING));

        $adopted = AuditLogRows::single($this->connection, 'SOURCE_MAPPING_CHANGED');
        self::assertSame(self::OTHER_COMMERCIAL_MANAGER, $adopted['user_id']);
        self::assertSame('adopted', $adopted['metadata']['change']);
        self::assertSame(self::OTHER_COMMERCIAL_MANAGER, $adopted['metadata']['owner_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $adopted['metadata']['previous_owner_id']);
    }

    public function testACompletedSyncIsAuditedAsTheOwnerAndTheImportAsAnUpload(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->put('1Tarifas', 'Tarifas.pdf', self::pdf('tarifas'));

        $runId = $this->sync();

        $row = AuditLogRows::single($this->connection, 'SOURCE_SYNC_COMPLETED');
        self::assertSame($runId, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame([self::COMMERCIAL], $row['department_ids_snapshot']);
        self::assertSame([
            'department_id' => self::COMMERCIAL,
            'files_changed' => 0,
            'files_duplicate' => 0,
            'files_new' => 2,
            'files_removed' => 0,
            'files_seen' => 2,
            'files_skipped' => 0,
            'files_unchanged' => 0,
            'mapping_id' => self::MAPPING,
            'requested_by' => null,
            'trigger' => 'cli',
        ], self::sorted($row['metadata']));

        $uploads = AuditLogRows::all($this->connection, 'DOCUMENT_UPLOADED');
        self::assertCount(2, $uploads);
        foreach ($uploads as $upload) {
            self::assertSame('google_drive', $upload['metadata']['source']);
            self::assertSame(self::COMMERCIAL_MANAGER, $upload['user_id']);
        }
    }

    public function testAFailedSyncIsAuditedWithTheErrorRedacted(): void
    {
        $this->remote->failListing(RemoteSourceUnavailable::because('HTTP 503 tras enviar Bearer '.self::TOKEN));

        $runId = $this->sync();

        $row = AuditLogRows::single($this->connection, 'SOURCE_SYNC_FAILED');
        self::assertSame($runId, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame(self::MAPPING, $row['metadata']['mapping_id']);
        self::assertSame(self::COMMERCIAL, $row['metadata']['department_id']);
        self::assertSame('cli', $row['metadata']['trigger']);
        self::assertIsString($row['metadata']['error']);
        self::assertStringContainsString('HTTP 503', $row['metadata']['error']);
        self::assertStringNotContainsString(self::TOKEN, $row['metadata']['error']);
    }

    public function testAModifiedFileIsAuditedAsAContentReplacement(): void
    {
        $this->put('1Tarifas', 'Tarifas 2027.pdf', self::pdf('precio 100'));
        $this->sync();
        $documentId = $this->documentIdOf('1Tarifas');

        $this->put('1Tarifas', 'Tarifas 2027 v2.pdf', self::pdf('precio 120'));
        $this->sync();

        $row = AuditLogRows::single($this->connection, 'DOCUMENT_CONTENT_REPLACED');
        self::assertSame($documentId, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame([
            'content_hash' => hash('sha256', self::pdf('precio 120')),
            'department_id' => self::COMMERCIAL,
            'external_id' => '1Tarifas',
            'file_name' => 'Tarifas 2027 v2.pdf',
            'generation' => 2,
            'mapping_id' => self::MAPPING,
            'previous_content_hash' => hash('sha256', self::pdf('precio 100')),
            'previous_file_name' => 'Tarifas 2027.pdf',
            'size_bytes' => \strlen(self::pdf('precio 120')),
            'trigger' => 'cli',
        ], self::sorted($row['metadata']));
    }

    public function testAFileDeletedInDriveIsAuditedAsRemovedAtSource(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->sync();
        $documentId = $this->documentIdOf('1Oferta');

        $this->remote->removeFile('1Oferta');
        $this->sync();

        $row = AuditLogRows::single($this->connection, 'DOCUMENT_REMOVED_AT_SOURCE');
        self::assertSame($documentId, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame([
            'deleted_chunk_count' => 0,
            'department_id' => self::COMMERCIAL,
            'external_id' => '1Oferta',
            'file_name' => 'Oferta.pdf',
            'mapping_id' => self::MAPPING,
            'previous_status' => 'pending',
            'reason' => 'deleted_at_source',
            'trigger' => 'cli',
        ], self::sorted($row['metadata']));
    }

    public function testUnlinkingIsAuditedWithEachRemovedDocument(): void
    {
        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->sync();

        $this->dispatch(new UnlinkFolder($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));

        $row = AuditLogRows::single($this->connection, 'SOURCE_FOLDER_UNLINKED');
        self::assertSame(self::MAPPING, $row['resource_id']);
        self::assertSame(self::COMMERCIAL_MANAGER, $row['user_id']);
        self::assertSame([
            'department_id' => self::COMMERCIAL,
            'remote_folder_id' => self::FOLDER,
            'remote_folder_name' => 'Comercial - Ofertas',
            'removed_document_count' => 1,
        ], self::sorted($row['metadata']));
        self::assertSame('unlinked', AuditLogRows::single($this->connection, 'DOCUMENT_REMOVED_AT_SOURCE')['metadata']['reason']);
    }

    /**
     * Recorre todas las acciones del Hito 2B con errores que arrastran
     * secretos y revisa la tabla entera, no solo las columnas esperadas.
     */
    public function testNoAuditEntryContainsCredentialsKeysOrTokens(): void
    {
        $leak = \sprintf('fallo: Authorization: Bearer %s {"private_key": "%s", "client_email": "x"} %s', self::TOKEN, addslashes(self::PRIVATE_KEY), self::CIPHERTEXT);
        $this->remote->rejectCredentials(RemoteAccessDenied::because($leak));
        $this->dispatch(new VerifySourceConnection($this->contextOf(self::ADMIN_USER), self::CONNECTION));
        $this->remote->rejectCredentials(null);
        $this->dispatch(new VerifySourceConnection($this->contextOf(self::ADMIN_USER), self::CONNECTION));

        $this->put('1Oferta', 'Oferta.pdf', self::pdf('oferta'));
        $this->sync();
        $this->remote->failListing(RemoteSourceUnavailable::because($leak));
        $this->sync();
        $this->remote->failListing(null);
        $this->dispatch(new UnlinkFolder($this->contextOf(self::COMMERCIAL_MANAGER), self::MAPPING));

        $dump = json_encode($this->connection->fetchAllAssociative('SELECT * FROM audit_logs'), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('SOURCE_SYNC_FAILED', $dump);
        self::assertStringContainsString('SOURCE_CONNECTION_VERIFIED', $dump);
        foreach ([self::TOKEN, 'ya29.', 'PRIVATE KEY', 'MIIEvQIBADANBgkqhkiG9w0BAQEFAASC', 'private_key', self::CIPHERTEXT, 'q0Rk1d6m3W9yVb8n', self::ENCRYPTED] as $secret) {
            self::assertStringNotContainsString($secret, $dump, 'audit_logs contiene '.$secret);
        }
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $metadata): array
    {
        ksort($metadata);

        return $metadata;
    }
}
