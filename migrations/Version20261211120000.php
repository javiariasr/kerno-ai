<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'DocumentIngestion: tablas documents y document_chunks (pgvector, HNSW y tsvector).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE EXTENSION IF NOT EXISTS vector');

        // documents: columnas e índices tal como los genera el mapeo XML más
        // DocumentSchemaListener (schema:validate los compara).
        $this->addSql('CREATE TABLE documents (department_id UUID NOT NULL, source VARCHAR(20) NOT NULL, external_id VARCHAR(255) DEFAULT NULL, original_filename VARCHAR(255) NOT NULL, format VARCHAR(10) NOT NULL, size_bytes BIGINT NOT NULL, content_hash_sha256 CHAR(64) NOT NULL, storage_key VARCHAR(255) NOT NULL, uploaded_by UUID NOT NULL, uploaded_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, status VARCHAR(20) NOT NULL, failure_reason VARCHAR(40) DEFAULT NULL, failure_detail VARCHAR(1000) DEFAULT NULL, attempts INT NOT NULL, generation INT NOT NULL, page_count INT DEFAULT NULL, chunk_count INT NOT NULL, embedding_model VARCHAR(100) DEFAULT NULL, processing_started_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, last_indexed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, deleted_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, version INT DEFAULT 1 NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql("CREATE INDEX idx_documents_in_progress ON documents (status, updated_at) WHERE ((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('extracting'::character varying)::text, ('embedding'::character varying)::text]))");
        $this->addSql("CREATE UNIQUE INDEX uniq_documents_department_hash_active ON documents (department_id, content_hash_sha256) WHERE ((status)::text <> 'deleted'::text)");
        $this->addSql('CREATE UNIQUE INDEX uniq_documents_id_department ON documents (id, department_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_documents_source_external ON documents (source, external_id) WHERE (external_id IS NOT NULL)');
        $this->addSql('CREATE INDEX idx_documents_department ON documents (department_id)');
        $this->addSql('CREATE INDEX idx_documents_uploaded_by ON documents (uploaded_by)');
        $this->addSql('ALTER TABLE documents ADD CONSTRAINT fk_documents_department FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE documents ADD CONSTRAINT fk_documents_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE RESTRICT');

        // Las mismas reglas que el dominio, para cualquier escritura que no
        // pase por la aplicación. Doctrine no compara los CHECK.
        $this->addSql(<<<'SQL'
            ALTER TABLE documents
                ADD CONSTRAINT chk_documents_status CHECK (status IN ('pending', 'extracting', 'embedding', 'indexed', 'failed', 'deleted')),
                ADD CONSTRAINT chk_documents_source CHECK (source IN ('upload', 'google_drive', 'sharepoint', 'smb')),
                ADD CONSTRAINT chk_documents_format CHECK (format IN ('pdf', 'docx', 'xlsx', 'pptx')),
                ADD CONSTRAINT chk_documents_content_hash CHECK (content_hash_sha256 ~ '^[0-9a-f]{64}$'),
                ADD CONSTRAINT chk_documents_size CHECK (size_bytes > 0),
                ADD CONSTRAINT chk_documents_counters CHECK (attempts >= 0 AND generation >= 1 AND chunk_count >= 0 AND (page_count IS NULL OR page_count >= 0)),
                ADD CONSTRAINT chk_documents_failure CHECK (
                    (status <> 'failed' OR failure_reason IS NOT NULL)
                    AND (failure_reason IS NULL OR status IN ('failed', 'deleted'))
                ),
                ADD CONSTRAINT chk_documents_deleted CHECK ((status = 'deleted') = (deleted_at IS NOT NULL)),
                ADD CONSTRAINT chk_documents_external CHECK ((source = 'upload') = (external_id IS NULL))
            SQL);

        // document_chunks: fuera del ORM (schema_filter en doctrine.yaml).
        // La FK compuesta obliga a que el departamento del fragmento sea el
        // de su documento: es el campo por el que se pre-filtra la búsqueda
        // vectorial (AGENTS.md, sección 4).
        $this->addSql(<<<'SQL'
            CREATE TABLE document_chunks (
                id UUID NOT NULL,
                document_id UUID NOT NULL,
                department_id UUID NOT NULL,
                chunk_index INT NOT NULL,
                content TEXT NOT NULL,
                section_path TEXT DEFAULT NULL,
                page_start INT DEFAULT NULL,
                page_end INT DEFAULT NULL,
                token_count INT NOT NULL,
                embedding vector(768) NOT NULL,
                metadata JSONB NOT NULL DEFAULT '{}'::jsonb,
                content_tsv tsvector GENERATED ALWAYS AS (
                    setweight(to_tsvector('spanish', coalesce(section_path, '')), 'A')
                    || setweight(to_tsvector('spanish', content), 'B')
                ) STORED,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT uniq_document_chunks_position UNIQUE (document_id, chunk_index),
                CONSTRAINT fk_document_chunks_document FOREIGN KEY (document_id, department_id)
                    REFERENCES documents (id, department_id) ON DELETE CASCADE,
                CONSTRAINT chk_document_chunks_index CHECK (chunk_index >= 0),
                CONSTRAINT chk_document_chunks_content CHECK (content <> ''),
                CONSTRAINT chk_document_chunks_tokens CHECK (token_count >= 0),
                CONSTRAINT chk_document_chunks_pages CHECK (
                    (page_start IS NULL AND page_end IS NULL)
                    OR (page_start >= 1 AND page_end >= page_start)
                )
            )
            SQL);
        $this->addSql('CREATE INDEX idx_document_chunks_department ON document_chunks (department_id)');
        $this->addSql('CREATE INDEX idx_document_chunks_tsv ON document_chunks USING GIN (content_tsv)');
        $this->addSql('CREATE INDEX idx_document_chunks_embedding ON document_chunks USING hnsw (embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE document_chunks');
        $this->addSql('DROP TABLE documents');
        // La extensión vector se queda: no la creó solo esta migración en
        // todas las instalaciones (IF NOT EXISTS) y borrarla no aporta nada.
    }
}
