<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation;

use App\KnowledgeRetrieval\Domain\Conversation\Exception\InvalidMessage;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\InvalidMessageTransition;
use App\KnowledgeRetrieval\Domain\Search\RelevancePolicy;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;

/**
 * Pregunta del usuario o respuesta del asistente.
 *
 * departmentIds son los departamentos de los fragmentos que recibió el
 * modelo, se citen o no: el texto puede contener datos de cualquiera de
 * ellos. Si el usuario pierde el acceso a uno, deja de ver la respuesta
 * (isVisibleWith) y esta no vuelve a entrar en un prompt.
 */
final class Message
{
    private MessageStatus $status;
    private string $content;
    private ?string $model = null;
    private ?int $retrievalMs = null;
    private ?int $generationMs = null;

    /** @var list<SourceDepartmentId> */
    private array $departmentIds = [];

    /** @var list<Citation> */
    private array $citations = [];

    private function __construct(
        private readonly MessageId $id,
        private readonly ConversationId $conversationId,
        private readonly MessageRole $role,
        string $content,
        MessageStatus $status,
        private readonly \DateTimeImmutable $createdAt,
    ) {
        $this->content = $content;
        $this->status = $status;
    }

    public static function question(MessageId $id, ConversationId $conversationId, string $content, \DateTimeImmutable $now): self
    {
        if ('' === trim($content)) {
            throw InvalidMessage::emptyContent();
        }

        return new self($id, $conversationId, MessageRole::User, $content, MessageStatus::Completed, $now);
    }

    public static function startAnswer(MessageId $id, ConversationId $conversationId, \DateTimeImmutable $now): self
    {
        return new self($id, $conversationId, MessageRole::Assistant, '', MessageStatus::Streaming, $now);
    }

    /**
     * Las fuentes ya están elegidas. Se registra antes de llamar al modelo,
     * para que una respuesta cortada a mitad conserve sus departamentos.
     *
     * @param list<SourceDepartmentId> $departmentIds
     */
    public function recordRetrieval(array $departmentIds, int $retrievalMs): void
    {
        if (MessageStatus::Streaming !== $this->status) {
            throw InvalidMessageTransition::of($this->id, $this->status, MessageStatus::Streaming);
        }

        $unique = [];
        foreach ($departmentIds as $departmentId) {
            $unique[$departmentId->value] = $departmentId;
        }
        ksort($unique);

        $this->departmentIds = array_values($unique);
        $this->retrievalMs = self::duration($retrievalMs);
    }

    /**
     * @param list<Citation> $citations
     */
    public function complete(string $content, array $citations, string $model, int $generationMs): void
    {
        $this->assertCanBecome(MessageStatus::Completed);
        if ('' === trim($content)) {
            throw InvalidMessage::emptyContent();
        }
        if ([] === $citations) {
            throw InvalidMessage::withoutCitations();
        }
        $this->finishWithText(MessageStatus::Completed, $content, $citations, $model, $generationMs);
    }

    /**
     * Sin información suficiente. El texto es fijo y no contiene nada de los
     * documentos, así que no conserva sus departamentos: se puede mostrar
     * siempre. model y generationMs solo si el rechazo vino después de llamar
     * al modelo, porque su respuesta no citaba ninguna fuente.
     */
    public function refuse(?string $model = null, ?int $generationMs = null): void
    {
        $this->assertCanBecome(MessageStatus::Refused);
        $generationMs = null === $generationMs ? null : self::duration($generationMs);

        $this->status = MessageStatus::Refused;
        $this->content = RelevancePolicy::REFUSAL;
        $this->departmentIds = [];
        $this->model = $model;
        $this->generationMs = $generationMs;
    }

    /**
     * Cortada a mitad: se guarda el texto que hubiera, aunque esté vacío.
     *
     * @param list<Citation> $citations
     */
    public function interrupt(string $partialContent, array $citations, string $model, int $generationMs): void
    {
        $this->assertCanBecome(MessageStatus::Interrupted);
        $this->finishWithText(MessageStatus::Interrupted, $partialContent, $citations, $model, $generationMs);
    }

    /**
     * Sin texto, pero con las fuentes encontradas como citas: el usuario puede
     * consultarlas o repetir la pregunta.
     *
     * @param list<Citation> $sources
     */
    public function fail(array $sources = []): void
    {
        $this->assertCanBecome(MessageStatus::Failed);
        if ([] !== $sources && [] === $this->departmentIds) {
            throw InvalidMessage::withoutSources();
        }
        $this->status = MessageStatus::Failed;
        $this->citations = $sources;
    }

    /**
     * @param list<SourceDepartmentId> $authorizedDepartments
     */
    public function isVisibleWith(array $authorizedDepartments): bool
    {
        return array_all(
            $this->departmentIds,
            static fn (SourceDepartmentId $used): bool => array_any(
                $authorizedDepartments,
                static fn (SourceDepartmentId $authorized): bool => $authorized->equals($used),
            ),
        );
    }

    public function id(): MessageId
    {
        return $this->id;
    }

    public function conversationId(): ConversationId
    {
        return $this->conversationId;
    }

    public function role(): MessageRole
    {
        return $this->role;
    }

    public function status(): MessageStatus
    {
        return $this->status;
    }

    public function content(): string
    {
        return $this->content;
    }

    public function model(): ?string
    {
        return $this->model;
    }

    public function retrievalMs(): ?int
    {
        return $this->retrievalMs;
    }

    public function generationMs(): ?int
    {
        return $this->generationMs;
    }

    /**
     * @return list<SourceDepartmentId>
     */
    public function departmentIds(): array
    {
        return $this->departmentIds;
    }

    /**
     * @return list<Citation>
     */
    public function citations(): array
    {
        return $this->citations;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @param list<Citation> $citations
     */
    private function finishWithText(MessageStatus $status, string $content, array $citations, string $model, int $generationMs): void
    {
        // Sin departamentos, isVisibleWith() mostraría el texto a cualquiera.
        if ([] === $this->departmentIds && '' !== trim($content)) {
            throw InvalidMessage::withoutSources();
        }
        $seen = [];
        foreach ($citations as $citation) {
            if (isset($seen[$citation->index])) {
                throw InvalidMessage::duplicatedCitation($citation->index);
            }
            $seen[$citation->index] = true;
        }
        $generationMs = self::duration($generationMs);

        $this->status = $status;
        $this->content = $content;
        $this->citations = $citations;
        $this->model = $model;
        $this->generationMs = $generationMs;
    }

    private function assertCanBecome(MessageStatus $target): void
    {
        if (!$this->status->canTransitionTo($target)) {
            throw InvalidMessageTransition::of($this->id, $this->status, $target);
        }
    }

    private static function duration(int $milliseconds): int
    {
        return $milliseconds >= 0 ? $milliseconds : throw InvalidMessage::negativeDuration($milliseconds);
    }
}
