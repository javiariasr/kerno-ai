<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Conversation;

use App\KnowledgeRetrieval\Application\Chat\SourceView;
use App\KnowledgeRetrieval\Domain\Conversation\Message;
use App\KnowledgeRetrieval\Domain\Conversation\MessageRole;
use App\KnowledgeRetrieval\Domain\Conversation\MessageStatus;

final readonly class MessageView
{
    /**
     * @param string           $text      pregunta, en texto plano; vacío en las respuestas
     * @param string           $html      respuesta, ya saneada; vacío en las preguntas
     * @param list<SourceView> $sources   fuentes citadas o, si falló, las encontradas
     * @param bool             $isHidden  el usuario ha perdido el acceso a un departamento de las fuentes
     */
    private function __construct(
        public string $id,
        public MessageRole $role,
        public MessageStatus $status,
        public string $text,
        public string $html,
        public array $sources,
        public bool $isHidden,
        public ?string $model,
        public ?int $retrievalMs,
        public ?int $generationMs,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    public static function question(Message $message): self
    {
        return new self($message->id()->value, $message->role(), $message->status(), $message->content(), '', [], false, null, null, null, $message->createdAt());
    }

    /**
     * @param list<SourceView> $sources
     */
    public static function answer(Message $message, string $html, array $sources): self
    {
        return new self($message->id()->value, $message->role(), $message->status(), '', $html, $sources, false, $message->model(), $message->retrievalMs(), $message->generationMs(), $message->createdAt());
    }

    /**
     * Sin texto, fuentes ni títulos de documentos.
     */
    public static function hidden(Message $message): self
    {
        return new self($message->id()->value, $message->role(), $message->status(), '', '', [], true, null, null, null, $message->createdAt());
    }
}
