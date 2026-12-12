<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat;

use App\KnowledgeRetrieval\Domain\Conversation\Message;
use App\KnowledgeRetrieval\Domain\Conversation\MessageRole;
use App\KnowledgeRetrieval\Domain\Conversation\MessageStatus;
use App\KnowledgeRetrieval\Domain\Grounding\ConversationTurn;
use App\KnowledgeRetrieval\Domain\Search\SearchQuery;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;

/**
 * Lo que una pregunta de seguimiento necesita de la conversación.
 */
final readonly class ChatHistory
{
    /** Mensajes que hay que leer: tres turnos, aunque alguno no sirva. */
    public const int MESSAGES = 10;
    private const int MAX_TURNS = 3;

    /**
     * @param list<ConversationTurn> $turns
     */
    private function __construct(
        public ?string $previousQuestion,
        public array $turns,
    ) {
    }

    /**
     * Solo entran respuestas completas cuyas fuentes sean todas de los
     * departamentos en los que se busca ahora (D38). Son un subconjunto de los
     * autorizados, así que una respuesta de un departamento revocado queda
     * fuera, y también la de uno que el usuario ha dejado sin seleccionar.
     *
     * @param list<Message>            $messages    del más antiguo al más reciente
     * @param list<SourceDepartmentId> $departments
     */
    public static function from(array $messages, array $departments): self
    {
        $previousQuestion = null;
        $turns = [];
        foreach ($messages as $message) {
            if (MessageRole::User === $message->role()) {
                $previousQuestion = $message->content();
                continue;
            }
            if (null !== $previousQuestion && MessageStatus::Completed === $message->status() && $message->isVisibleWith($departments)) {
                $turns[] = new ConversationTurn($previousQuestion, $message->content(), $message->departmentIds());
            }
        }

        return new self($previousQuestion, \array_slice($turns, -self::MAX_TURNS));
    }

    /**
     * Una pregunta de seguimiento («¿y el plan básico?») no dice de qué trata:
     * se busca junto con la anterior, que se recorta si no caben las dos.
     */
    public function searchText(string $question): string
    {
        $room = SearchQuery::MAX_LENGTH - mb_strlen($question) - 1;
        if (null === $this->previousQuestion || $room < 1) {
            return $question;
        }

        return mb_substr($this->previousQuestion, 0, $room).' '.$question;
    }
}
