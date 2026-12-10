<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210144259 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'IdentityAccess: departamentos, usuarios y pertenencia usuario-departamento.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE departments (code VARCHAR(32) NOT NULL, name VARCHAR(120) NOT NULL, active BOOLEAN NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_16AEB8D477153098 ON departments (code)');

        $this->addSql('CREATE TABLE users (email VARCHAR(180) NOT NULL, full_name VARCHAR(150) NOT NULL, role VARCHAR(20) NOT NULL, password_hash VARCHAR(255) NOT NULL, active BOOLEAN NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_1483A5E9E7927C74 ON users (email)');
        // Doctrine no gestiona los CHECK: protege frente a escrituras que no
        // pasen por el dominio (SQL manual, futuras integraciones).
        $this->addSql("ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('ROLE_ADMIN', 'ROLE_MANAGER', 'ROLE_USER'))");

        $this->addSql('CREATE TABLE user_departments (assigned_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, user_id UUID NOT NULL, department_id UUID NOT NULL, PRIMARY KEY (user_id, department_id))');
        $this->addSql('CREATE INDEX IDX_BFB57141A76ED395 ON user_departments (user_id)');
        $this->addSql('CREATE INDEX IDX_BFB57141AE80F5DF ON user_departments (department_id)');
        $this->addSql('ALTER TABLE user_departments ADD CONSTRAINT FK_BFB57141A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE user_departments ADD CONSTRAINT FK_BFB57141AE80F5DF FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_departments');
        $this->addSql('DROP TABLE users');
        $this->addSql('DROP TABLE departments');
    }
}
