<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Claves foráneas de las tablas del chat. Las entidades se referencian por
 * id, sin asociaciones de Doctrine, así que se añaden aquí para que
 * schema:validate y migrations:diff las reconozcan, como en DocumentIngestion.
 * También heartbeat_at, que solo usa DoctrineConversationRepository: es un
 * dato del proceso que responde, no de la conversación.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchemaTable)]
final class ChatSchemaListener
{
    /**
     * tabla => [columna, tabla referenciada, nombre de la FK]
     */
    private const array FOREIGN_KEYS = [
        'chat_conversations' => ['user_id', 'users', 'fk_chat_conversations_user'],
        'chat_messages' => ['conversation_id', 'chat_conversations', 'fk_chat_messages_conversation'],
        'chat_citations' => ['message_id', 'chat_messages', 'fk_chat_citations_message'],
    ];

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $event): void
    {
        $table = $event->getClassTable();
        if (!isset(self::FOREIGN_KEYS[$table->getName()])) {
            return;
        }

        [$column, $foreignTable, $name] = self::FOREIGN_KEYS[$table->getName()];
        if ('chat_messages' === $table->getName()) {
            $table->addColumn('heartbeat_at', Types::DATETIMETZ_IMMUTABLE, ['notnull' => false]);
        }
        if ('chat_citations' === $table->getName()) {
            // Con nombre explícito; si no, DBAL crea otro para respaldar la FK.
            $table->addIndex([$column], 'idx_chat_citations_message');
        }
        $table->addForeignKeyConstraint($foreignTable, [$column], ['id'], ['onDelete' => 'CASCADE'], $name);
    }
}
