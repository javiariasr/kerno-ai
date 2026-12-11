<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Claves foráneas de las tablas de orígenes remotos (Hito 2B). Las entidades
 * se referencian por id, sin asociaciones de Doctrine (Domain no las tiene),
 * así que las FK se añaden aquí para que schema:validate y migrations:diff
 * las reconozcan, igual que DocumentSchemaListener.
 *
 * Borrar una vinculación borra en cascada sus archivos rastreados y su
 * historial; todo lo demás es RESTRICT.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchemaTable)]
final class SourceSchemaListener
{
    /**
     * tabla => [[columna, tabla referenciada, ON DELETE, nombre de la FK, nombre del índice]]
     */
    private const array FOREIGN_KEYS = [
        'source_connections' => [
            ['created_by', 'users', 'RESTRICT', 'fk_source_connections_created_by', 'idx_source_connections_created_by'],
        ],
        'folder_department_mappings' => [
            ['connection_id', 'source_connections', 'RESTRICT', 'fk_folder_mappings_connection', 'idx_folder_mappings_connection'],
            ['department_id', 'departments', 'RESTRICT', 'fk_folder_mappings_department', 'idx_folder_mappings_department'],
            ['linked_by', 'users', 'RESTRICT', 'fk_folder_mappings_linked_by', 'idx_folder_mappings_linked_by'],
            ['owner_id', 'users', 'RESTRICT', 'fk_folder_mappings_owner', 'idx_folder_mappings_owner'],
        ],
        'tracked_remote_files' => [
            ['mapping_id', 'folder_department_mappings', 'CASCADE', 'fk_tracked_remote_files_mapping', 'idx_tracked_remote_files_mapping'],
            ['document_id', 'documents', 'RESTRICT', 'fk_tracked_remote_files_document', 'idx_tracked_remote_files_document'],
            ['duplicate_of', 'documents', 'RESTRICT', 'fk_tracked_remote_files_duplicate_of', 'idx_tracked_remote_files_duplicate_of'],
        ],
        'source_sync_runs' => [
            ['mapping_id', 'folder_department_mappings', 'CASCADE', 'fk_source_sync_runs_mapping', 'idx_source_sync_runs_mapping'],
            ['requested_by', 'users', 'RESTRICT', 'fk_source_sync_runs_requested_by', 'idx_source_sync_runs_requested_by'],
        ],
    ];

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $event): void
    {
        $table = $event->getClassTable();
        $foreignKeys = self::FOREIGN_KEYS[$table->getName()] ?? [];

        foreach ($foreignKeys as [$column, $foreignTable, $onDelete, $name, $index]) {
            // Índice propio con nombre explícito; si no, DBAL crea otro con
            // nombre generado para respaldar la FK.
            $table->addIndex([$column], $index);
            $table->addForeignKeyConstraint($foreignTable, [$column], ['id'], ['onDelete' => $onDelete], $name);
        }
    }
}
