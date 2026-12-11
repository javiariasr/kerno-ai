<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211172637 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'DocumentIngestion (Hito 2B): conexiones, vinculaciones de carpetas, archivos rastreados y sincronizaciones; unicidad de documentos remotos por departamento.';
    }

    public function up(Schema $schema): void
    {
        // Columnas e índices tal como los generan los mapeos XML más
        // SourceSchemaListener (schema:validate los compara).
        $this->addSql('CREATE TABLE source_connections (provider VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL, encrypted_credentials VARCHAR(16000) NOT NULL, principal_email VARCHAR(180) NOT NULL, status VARCHAR(20) NOT NULL, last_checked_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_error VARCHAR(1000) DEFAULT NULL, created_by UUID NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, version INT DEFAULT 1 NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_source_connections_principal ON source_connections (provider, principal_email)');
        $this->addSql('CREATE INDEX idx_source_connections_created_by ON source_connections (created_by)');
        $this->addSql('ALTER TABLE source_connections ADD CONSTRAINT fk_source_connections_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT');

        $this->addSql('CREATE TABLE folder_department_mappings (connection_id UUID NOT NULL, remote_folder_id VARCHAR(255) NOT NULL, remote_folder_name VARCHAR(255) NOT NULL, remote_drive_id VARCHAR(255) DEFAULT NULL, department_id UUID NOT NULL, linked_by UUID NOT NULL, owner_id UUID NOT NULL, status VARCHAR(20) NOT NULL, suspension_reason VARCHAR(40) DEFAULT NULL, last_synced_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, last_sync_status VARCHAR(20) DEFAULT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, version INT DEFAULT 1 NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_folder_mappings_department_folder ON folder_department_mappings (department_id, remote_folder_id)');
        $this->addSql('CREATE INDEX idx_folder_mappings_connection ON folder_department_mappings (connection_id)');
        $this->addSql('CREATE INDEX idx_folder_mappings_department ON folder_department_mappings (department_id)');
        $this->addSql('CREATE INDEX idx_folder_mappings_linked_by ON folder_department_mappings (linked_by)');
        $this->addSql('CREATE INDEX idx_folder_mappings_owner ON folder_department_mappings (owner_id)');
        $this->addSql('ALTER TABLE folder_department_mappings ADD CONSTRAINT fk_folder_mappings_connection FOREIGN KEY (connection_id) REFERENCES source_connections (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE folder_department_mappings ADD CONSTRAINT fk_folder_mappings_department FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE folder_department_mappings ADD CONSTRAINT fk_folder_mappings_linked_by FOREIGN KEY (linked_by) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE folder_department_mappings ADD CONSTRAINT fk_folder_mappings_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE RESTRICT');

        $this->addSql('CREATE TABLE source_sync_runs (mapping_id UUID NOT NULL, trigger_type VARCHAR(20) NOT NULL, requested_by UUID DEFAULT NULL, status VARCHAR(20) NOT NULL, queued_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, started_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, finished_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, files_seen INT NOT NULL, files_new INT NOT NULL, files_changed INT NOT NULL, files_unchanged INT NOT NULL, files_removed INT NOT NULL, files_skipped INT NOT NULL, files_duplicate INT NOT NULL, error VARCHAR(1000) DEFAULT NULL, version INT DEFAULT 1 NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_source_sync_runs_mapping_queued ON source_sync_runs (mapping_id, queued_at)');
        // Una sola ejecución en cola o en curso por vinculación (D24).
        $this->addSql("CREATE UNIQUE INDEX uniq_source_sync_runs_active ON source_sync_runs (mapping_id) WHERE ((status)::text = ANY (ARRAY[('queued'::character varying)::text, ('running'::character varying)::text]))");
        $this->addSql('CREATE INDEX idx_source_sync_runs_mapping ON source_sync_runs (mapping_id)');
        $this->addSql('CREATE INDEX idx_source_sync_runs_requested_by ON source_sync_runs (requested_by)');
        $this->addSql('ALTER TABLE source_sync_runs ADD CONSTRAINT fk_source_sync_runs_mapping FOREIGN KEY (mapping_id) REFERENCES folder_department_mappings (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE source_sync_runs ADD CONSTRAINT fk_source_sync_runs_requested_by FOREIGN KEY (requested_by) REFERENCES users (id) ON DELETE RESTRICT');

        $this->addSql('CREATE TABLE tracked_remote_files (mapping_id UUID NOT NULL, external_id VARCHAR(255) NOT NULL, remote_name VARCHAR(255) NOT NULL, remote_mime_type VARCHAR(255) NOT NULL, remote_size_bytes BIGINT DEFAULT NULL, remote_modified_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, remote_fingerprint VARCHAR(120) NOT NULL, status VARCHAR(30) NOT NULL, document_id UUID DEFAULT NULL, duplicate_of UUID DEFAULT NULL, content_hash_sha256 CHAR(64) DEFAULT NULL, detail VARCHAR(1000) DEFAULT NULL, first_seen_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_seen_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_seen_run_id UUID NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, version INT DEFAULT 1 NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_tracked_remote_files_mapping_external ON tracked_remote_files (mapping_id, external_id)');
        $this->addSql('CREATE INDEX idx_tracked_remote_files_mapping ON tracked_remote_files (mapping_id)');
        $this->addSql('CREATE INDEX idx_tracked_remote_files_document ON tracked_remote_files (document_id)');
        $this->addSql('CREATE INDEX idx_tracked_remote_files_duplicate_of ON tracked_remote_files (duplicate_of)');
        $this->addSql('ALTER TABLE tracked_remote_files ADD CONSTRAINT fk_tracked_remote_files_mapping FOREIGN KEY (mapping_id) REFERENCES folder_department_mappings (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tracked_remote_files ADD CONSTRAINT fk_tracked_remote_files_document FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE tracked_remote_files ADD CONSTRAINT fk_tracked_remote_files_duplicate_of FOREIGN KEY (duplicate_of) REFERENCES documents (id) ON DELETE RESTRICT');

        // D20: un documento vivo por (departamento, origen, archivo remoto).
        $this->addSql('DROP INDEX uniq_documents_source_external');
        $this->addSql("CREATE UNIQUE INDEX uniq_documents_department_source_external ON documents (department_id, source, external_id) WHERE ((status)::text <> 'deleted'::text)");

        // Las mismas reglas que el dominio, para cualquier escritura que no
        // pase por la aplicación. Doctrine no compara los CHECK.
        $this->addSql(<<<'SQL'
            ALTER TABLE source_connections
                ADD CONSTRAINT chk_source_connections_provider CHECK (provider IN ('google_drive')),
                ADD CONSTRAINT chk_source_connections_status CHECK (status IN ('active', 'invalid')),
                ADD CONSTRAINT chk_source_connections_error CHECK (status <> 'invalid' OR last_error IS NOT NULL),
                -- También impide guardar por error unas credenciales en claro (D14).
                ADD CONSTRAINT chk_source_connections_credentials CHECK (encrypted_credentials ~ '^v[1-9][0-9]{0,2}:[A-Za-z0-9+/]+={0,2}$')
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_department_mappings
                ADD CONSTRAINT chk_folder_mappings_status CHECK (status IN ('active', 'paused', 'suspended')),
                ADD CONSTRAINT chk_folder_mappings_suspension CHECK (
                    (status = 'suspended') = (suspension_reason IS NOT NULL)
                    AND (suspension_reason IS NULL OR suspension_reason IN ('owner_not_authorized'))
                ),
                ADD CONSTRAINT chk_folder_mappings_last_sync_status CHECK (last_sync_status IS NULL OR last_sync_status IN ('succeeded', 'failed'))
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE source_sync_runs
                ADD CONSTRAINT chk_source_sync_runs_trigger CHECK (trigger_type IN ('scheduled', 'manual', 'cli')),
                ADD CONSTRAINT chk_source_sync_runs_status CHECK (status IN ('queued', 'running', 'succeeded', 'failed')),
                ADD CONSTRAINT chk_source_sync_runs_requester CHECK ((trigger_type = 'manual') = (requested_by IS NOT NULL)),
                ADD CONSTRAINT chk_source_sync_runs_counters CHECK (
                    files_seen >= 0 AND files_new >= 0 AND files_changed >= 0 AND files_unchanged >= 0
                    AND files_removed >= 0 AND files_skipped >= 0 AND files_duplicate >= 0
                ),
                ADD CONSTRAINT chk_source_sync_runs_started CHECK (
                    (status <> 'queued' OR started_at IS NULL)
                    AND (status NOT IN ('running', 'succeeded') OR started_at IS NOT NULL)
                ),
                ADD CONSTRAINT chk_source_sync_runs_finished CHECK ((status IN ('succeeded', 'failed')) = (finished_at IS NOT NULL)),
                ADD CONSTRAINT chk_source_sync_runs_error CHECK ((status = 'failed') = (error IS NOT NULL))
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE tracked_remote_files
                ADD CONSTRAINT chk_tracked_remote_files_status CHECK (status IN ('pending', 'tracked', 'duplicate', 'skipped_unsupported', 'skipped_too_large', 'skipped_export_too_large', 'import_failed')),
                ADD CONSTRAINT chk_tracked_remote_files_tracked CHECK (status <> 'tracked' OR (document_id IS NOT NULL AND content_hash_sha256 IS NOT NULL)),
                ADD CONSTRAINT chk_tracked_remote_files_duplicate CHECK ((status = 'duplicate') = (duplicate_of IS NOT NULL)),
                ADD CONSTRAINT chk_tracked_remote_files_without_document CHECK (
                    status NOT IN ('duplicate', 'skipped_unsupported', 'skipped_too_large', 'skipped_export_too_large') OR document_id IS NULL
                ),
                ADD CONSTRAINT chk_tracked_remote_files_failure CHECK (status <> 'import_failed' OR detail IS NOT NULL),
                ADD CONSTRAINT chk_tracked_remote_files_content_hash CHECK (content_hash_sha256 IS NULL OR content_hash_sha256 ~ '^[0-9a-f]{64}$'),
                ADD CONSTRAINT chk_tracked_remote_files_size CHECK (remote_size_bytes IS NULL OR remote_size_bytes >= 0)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE tracked_remote_files');
        $this->addSql('DROP TABLE source_sync_runs');
        $this->addSql('DROP TABLE folder_department_mappings');
        $this->addSql('DROP TABLE source_connections');
        // Falla si ya hay el mismo archivo remoto en dos departamentos: el
        // índice anterior no lo permitía.
        $this->addSql('DROP INDEX uniq_documents_department_source_external');
        $this->addSql('CREATE UNIQUE INDEX uniq_documents_source_external ON documents (source, external_id) WHERE (external_id IS NOT NULL)');
    }
}
