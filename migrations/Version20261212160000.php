<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'KnowledgeRetrieval (Hito 3): conversaciones, mensajes y citas del chat, con borrado en cascada y citas inmutables.';
    }

    public function up(Schema $schema): void
    {
        // CASCADE en toda la cadena, usuario incluido: una supresión RGPD no
        // debe dejar mensajes ni citas (D38).
        $this->addSql('CREATE TABLE chat_conversations (title VARCHAR(80) NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, id UUID NOT NULL, user_id UUID NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_chat_conversations_user_updated ON chat_conversations (user_id, updated_at)');
        $this->addSql('ALTER TABLE chat_conversations ADD CONSTRAINT fk_chat_conversations_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');

        $this->addSql('CREATE TABLE chat_messages (status VARCHAR(20) NOT NULL, content TEXT NOT NULL, model VARCHAR(100) DEFAULT NULL, retrieval_ms INT DEFAULT NULL, generation_ms INT DEFAULT NULL, department_ids JSONB NOT NULL, id UUID NOT NULL, conversation_id UUID NOT NULL, role VARCHAR(20) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_chat_messages_conversation_created ON chat_messages (conversation_id, created_at, id)');
        $this->addSql("CREATE INDEX idx_chat_messages_streaming ON chat_messages (conversation_id) WHERE ((status)::text = 'streaming'::text)");
        $this->addSql('ALTER TABLE chat_messages ADD CONSTRAINT fk_chat_messages_conversation FOREIGN KEY (conversation_id) REFERENCES chat_conversations (id) ON DELETE CASCADE');
        $this->addSql("ALTER TABLE chat_messages ADD CONSTRAINT chk_chat_messages_role CHECK (role IN ('user', 'assistant'))");
        $this->addSql("ALTER TABLE chat_messages ADD CONSTRAINT chk_chat_messages_status CHECK (status IN ('streaming', 'completed', 'refused', 'interrupted', 'failed') AND (role = 'assistant' OR status = 'completed'))");
        $this->addSql('ALTER TABLE chat_messages ADD CONSTRAINT chk_chat_messages_durations CHECK (retrieval_ms >= 0 AND generation_ms >= 0)');
        // Un texto generado sin departamentos se mostraría a cualquiera que
        // abriese la conversación, aunque hubiera perdido el acceso.
        $this->addSql("ALTER TABLE chat_messages ADD CONSTRAINT chk_chat_messages_departments CHECK (jsonb_typeof(department_ids) = 'array' AND (role = 'user' OR status NOT IN ('completed', 'interrupted') OR content = '' OR jsonb_array_length(department_ids) > 0))");

        // document_id no es una FK: documents es de otro módulo (D29) y la
        // cita sobrevive al documento.
        $this->addSql('CREATE TABLE chat_citations (message_id UUID NOT NULL, citation_index INT NOT NULL, document_id UUID NOT NULL, document_title VARCHAR(255) NOT NULL, source_type VARCHAR(20) NOT NULL, external_id VARCHAR(255) DEFAULT NULL, location_label TEXT DEFAULT NULL, excerpt TEXT NOT NULL, content_hash CHAR(64) NOT NULL, document_generation INT NOT NULL, PRIMARY KEY (message_id, citation_index))');
        $this->addSql('CREATE INDEX idx_chat_citations_message ON chat_citations (message_id)');
        $this->addSql('ALTER TABLE chat_citations ADD CONSTRAINT fk_chat_citations_message FOREIGN KEY (message_id) REFERENCES chat_messages (id) ON DELETE CASCADE');
        $this->addSql("ALTER TABLE chat_citations ADD CONSTRAINT chk_chat_citations_values CHECK (citation_index >= 1 AND document_generation >= 1 AND content_hash ~ '^[0-9a-f]{64}$')");

        // D36: la cita es lo que se leyó al responder. Se bloquea cualquier
        // UPDATE y no solo el de algunas columnas: cambiar message_id,
        // citation_index o document_id atribuiría el texto a otra fuente.
        // DELETE sí se permite, porque lo necesita el borrado en cascada.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION chat_citations_block_update() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'chat_citations es inmutable: UPDATE no está permitido'
                    USING ERRCODE = 'restrict_violation';
            END;
            $$
            SQL);
        $this->addSql('CREATE TRIGGER chat_citations_block_update BEFORE UPDATE ON chat_citations FOR EACH ROW EXECUTE FUNCTION chat_citations_block_update()');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE chat_citations');
        $this->addSql('DROP FUNCTION chat_citations_block_update()');
        $this->addSql('DROP TABLE chat_messages');
        $this->addSql('DROP TABLE chat_conversations');
    }
}
