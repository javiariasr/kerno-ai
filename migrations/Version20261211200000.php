<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'DocumentIngestion (Hito 2B): latido de los schedules de Symfony Scheduler.';
    }

    public function up(Schema $schema): void
    {
        // No es una entidad: la escribe SchedulerHeartbeat con DBAL y está
        // fuera del schema_filter de doctrine.yaml.
        $this->addSql('CREATE TABLE scheduler_heartbeats (schedule_name VARCHAR(50) NOT NULL, last_beat_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, interval_seconds INT NOT NULL, PRIMARY KEY (schedule_name))');
        $this->addSql('ALTER TABLE scheduler_heartbeats ADD CONSTRAINT chk_scheduler_heartbeats_interval CHECK (interval_seconds > 0)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE scheduler_heartbeats');
    }
}
