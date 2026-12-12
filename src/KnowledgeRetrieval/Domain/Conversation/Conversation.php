<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation;

/**
 * Hilo de preguntas y respuestas de un usuario. Los mensajes se guardan
 * aparte (Message): una conversación larga no se carga entera para añadir
 * uno.
 *
 * No tiene borrado lógico: borrarla elimina también sus mensajes y citas, para
 * poder atender una solicitud de supresión.
 */
final class Conversation
{
    public const int TITLE_MAX_LENGTH = 80;

    private string $title;
    private \DateTimeImmutable $updatedAt;

    private function __construct(
        private readonly ConversationId $id,
        private readonly ConversationOwnerId $userId,
        string $title,
        private readonly \DateTimeImmutable $createdAt,
    ) {
        $this->title = self::shorten($title);
        $this->updatedAt = $createdAt;
    }

    /**
     * El título es el principio de la primera pregunta.
     */
    public static function start(ConversationId $id, ConversationOwnerId $userId, string $firstQuestion, \DateTimeImmutable $now): self
    {
        return new self($id, $userId, $firstQuestion, $now);
    }

    /**
     * Hay un mensaje nuevo: la lista ordena por la última actividad.
     */
    public function recordActivity(\DateTimeImmutable $now): void
    {
        $this->updatedAt = $now;
    }

    public function isOwnedBy(ConversationOwnerId $userId): bool
    {
        return $this->userId->equals($userId);
    }

    public function id(): ConversationId
    {
        return $this->id;
    }

    public function userId(): ConversationOwnerId
    {
        return $this->userId;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private static function shorten(string $text): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ('' === $title) {
            return 'Conversación sin título';
        }

        return mb_strlen($title) <= self::TITLE_MAX_LENGTH
            ? $title
            : rtrim(mb_substr($title, 0, self::TITLE_MAX_LENGTH - 1)).'…';
    }
}
