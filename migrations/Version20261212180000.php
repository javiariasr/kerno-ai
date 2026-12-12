<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'KnowledgeRetrieval (Hito 3): latido de las respuestas en curso, para cerrar pronto las que quedan huérfanas.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_messages ADD heartbeat_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_messages DROP heartbeat_at');
    }
}
