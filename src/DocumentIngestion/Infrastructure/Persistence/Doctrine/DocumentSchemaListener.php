<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Añade al esquema que genera Doctrine las claves foráneas de documents hacia
 * departments y users (decisión D12). No se mapean como asociaciones porque
 * serían entidades de IdentityAccess; sin este listener, schema:validate y
 * migrations:diff propondrían borrarlas.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchemaTable)]
final class DocumentSchemaListener
{
    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $event): void
    {
        $table = $event->getClassTable();
        if ('documents' !== $table->getName()) {
            return;
        }

        // Índices propios con nombre explícito; si no, DBAL crea otros con
        // nombre generado para respaldar cada FK.
        $table->addIndex(['department_id'], 'idx_documents_department');
        $table->addIndex(['uploaded_by'], 'idx_documents_uploaded_by');
        $table->addForeignKeyConstraint('departments', ['department_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_documents_department');
        $table->addForeignKeyConstraint('users', ['uploaded_by'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_documents_uploaded_by');
    }
}
