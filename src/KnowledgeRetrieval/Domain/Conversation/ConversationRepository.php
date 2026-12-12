<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation;

/**
 * Las lecturas piden siempre el dueño: una conversación ajena no se distingue
 * de una que no existe, tampoco para un administrador.
 */
interface ConversationRepository
{
    public function save(Conversation $conversation): void;

    public function saveMessage(Message $message): void;

    public function ofId(ConversationId $id, ConversationOwnerId $owner): ?Conversation;

    public function messageOfId(MessageId $id, ConversationOwnerId $owner): ?Message;

    /**
     * Últimos mensajes de la conversación, del más antiguo al más reciente.
     *
     * @return list<Message>
     */
    public function lastMessages(ConversationId $id, ConversationOwnerId $owner, int $limit): array;

    /**
     * Elimina la conversación con sus mensajes y citas, sin dejar copia.
     */
    public function delete(Conversation $conversation): void;
}
