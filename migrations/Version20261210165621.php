<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210165621 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'AuditCompliance: tabla audit_logs de solo inserción (triggers contra UPDATE, DELETE y TRUNCATE).';
    }

    public function up(Schema $schema): void
    {
        // Sin FK a users: el registro sobrevive a cualquier cambio en IdentityAccess.
        $this->addSql('CREATE TABLE audit_logs (timestamp_utc TIMESTAMP(0) WITH TIME ZONE NOT NULL, user_id UUID DEFAULT NULL, user_email VARCHAR(180) DEFAULT NULL, department_ids_snapshot JSONB NOT NULL, action_type VARCHAR(64) NOT NULL, resource_id VARCHAR(64) DEFAULT NULL, metadata_json JSONB NOT NULL, event_id UUID NOT NULL, PRIMARY KEY (event_id))');
        $this->addSql('CREATE INDEX idx_audit_logs_timestamp ON audit_logs (timestamp_utc)');
        $this->addSql('CREATE INDEX idx_audit_logs_user ON audit_logs (user_id)');
        $this->addSql('CREATE INDEX idx_audit_logs_action_timestamp ON audit_logs (action_type, timestamp_utc)');

        // Inmutabilidad en la propia base de datos, por si alguien escribe sin
        // pasar por la aplicación. El propietario de la tabla aún podría
        // desactivar los triggers: separar roles queda para el Hito 6.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION audit_logs_block_mutation() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'audit_logs es de solo inserción: % no está permitido', TG_OP
                    USING ERRCODE = 'insufficient_privilege';
            END;
            $$
            SQL);
        $this->addSql('CREATE TRIGGER audit_logs_block_update_delete BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_block_mutation()');
        $this->addSql('CREATE TRIGGER audit_logs_block_truncate BEFORE TRUNCATE ON audit_logs FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_block_mutation()');
        $this->addSql('REVOKE UPDATE, DELETE, TRUNCATE ON audit_logs FROM PUBLIC');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE audit_logs');
        $this->addSql('DROP FUNCTION audit_logs_block_mutation()');
    }
}
