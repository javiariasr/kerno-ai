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

    /**
     * Impide, hasta que termine la transacción, que otra petición del mismo
     * usuario empiece una respuesta: comprobar y crear quedan en un solo paso.
     */
    public function lockNewAnswers(ConversationOwnerId $owner): void;

    public function hasAnswerInProgress(ConversationOwnerId $owner): bool;

    /**
     * Marca como failed las respuestas en curso creadas antes de $before: su
     * proceso murió sin cerrarlas y bloquearían al usuario para siempre.
     */
    public function failStaleAnswers(ConversationOwnerId $owner, \DateTimeImmutable $before): void;

    /**
     * Bloquea la respuesta hasta el final de la transacción. False si ya no
     * está en curso: se borró su conversación o se dio por abandonada.
     */
    public function lockOpenAnswer(MessageId $id): bool;

    /**
     * Marca la respuesta como failed si sigue en curso, sin pasar por la
     * entidad: se usa tras un error inesperado, cuando puede estar a medias.
     */
    public function failOpenAnswer(MessageId $id): void;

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

    public function countMessages(ConversationId $id): int;
}
