<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat;

use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerDiscarded;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerFailed;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerFinished;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerStarted;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerText;
use App\KnowledgeRetrieval\Application\Chat\Stream\ChatEvent;
use App\KnowledgeRetrieval\Application\Chat\Stream\Heartbeat;
use App\KnowledgeRetrieval\Application\Chat\Stream\SourcesFound;
use App\KnowledgeRetrieval\Application\Conversation\ConversationAccess;
use App\KnowledgeRetrieval\Application\Event\CitedDocument;
use App\KnowledgeRetrieval\Application\Event\KnowledgeAnswered;
use App\KnowledgeRetrieval\Application\Event\KnowledgeQueried;
use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use App\KnowledgeRetrieval\Domain\Completion\ChatCompletionStream;
use App\KnowledgeRetrieval\Domain\Completion\ChatFailure;
use App\KnowledgeRetrieval\Domain\Completion\CompletionMetrics;
use App\KnowledgeRetrieval\Domain\Completion\Exception\ChatModelUnavailable;
use App\KnowledgeRetrieval\Domain\Conversation\Citation;
use App\KnowledgeRetrieval\Domain\Conversation\Conversation;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationId;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationOwnerId;
use App\KnowledgeRetrieval\Domain\Conversation\ConversationRepository;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\AnswerInProgress;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\ConversationNotFound;
use App\KnowledgeRetrieval\Domain\Conversation\Message;
use App\KnowledgeRetrieval\Domain\Conversation\MessageId;
use App\KnowledgeRetrieval\Domain\Grounding\CitationExtractorAndValidator;
use App\KnowledgeRetrieval\Domain\Grounding\Exception\PromptDoesNotFit;
use App\KnowledgeRetrieval\Domain\Grounding\GroundedPrompt;
use App\KnowledgeRetrieval\Domain\Grounding\GroundedPromptBuilder;
use App\KnowledgeRetrieval\Domain\Grounding\ValidatedAnswer;
use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidSearchQuery;
use App\KnowledgeRetrieval\Domain\Search\RelevancePolicy;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;
use App\KnowledgeRetrieval\Domain\Search\SearchQuery;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Application\Id\IdGenerator;
use App\Shared\Application\Transaction\TransactionRunner;
use App\Shared\Domain\Clock\Clock;

/**
 * Responde una pregunta con la documentación autorizada (D37).
 *
 * No pasa por command.bus: generar puede llevar minutos y no debe mantener
 * una transacción abierta. Usa transacciones cortas, cada una con los eventos
 * que la auditan: apertura (pregunta y respuesta en curso), resultado de la
 * búsqueda y cierre. Si la búsqueda no basta para responder, las dos últimas
 * son una sola.
 *
 * Quien lo usa activa AbortSignal cuando el usuario se desconecta y sigue
 * iterando hasta el final. Si abandona la iteración, la respuesta se cierra
 * igualmente como interrumpida.
 */
final readonly class ChatOrchestrator
{
    public const int MAX_GENERATION_SECONDS = 600;

    /**
     * Una respuesta sin latidos durante este tiempo se da por muerta. Entre
     * crearla y el primer latido está la búsqueda, que espera hasta 15 s por
     * el embedding (OLLAMA_QUERY_EMBEDDING_TIMEOUT).
     */
    private const int STALE_AFTER_SECONDS = 60;
    private const int HEARTBEAT_SECONDS = 10;

    public function __construct(
        private ConversationAccess $access,
        private ConversationRepository $conversations,
        private KnowledgeRetriever $retriever,
        private RelevancePolicy $relevance,
        private GroundedPromptBuilder $prompts,
        private ChatCompletionStream $model,
        private CitationExtractorAndValidator $citations,
        private AnswerRenderer $renderer,
        private TransactionRunner $transactions,
        private EventBus $events,
        private IdGenerator $ids,
        private Clock $clock,
    ) {
    }

    /**
     * Valida y guarda la pregunta antes de devolver el generador, para que
     * los errores lleguen cuando aún se puede responder con un código HTTP.
     *
     * @return \Generator<int, ChatEvent, void, void>
     *
     * @throws InvalidSearchQuery   pregunta vacía, demasiado larga o que no es UTF-8
     * @throws AccessDenied         departamento elegido sin autorización
     * @throws ConversationNotFound la conversación no existe o es de otro usuario
     * @throws AnswerInProgress     el usuario ya tiene otra respuesta en curso
     */
    public function ask(AskQuestion $question, AbortSignal $signal): \Generator
    {
        $departments = self::departments($question);
        $text = self::questionText($question->question, $departments);
        $opened = $this->transactions->run(fn (): OpenedAnswer => $this->open($question, $text, $departments));

        return $this->answer($opened, $departments, $signal);
    }

    /**
     * @param list<SourceDepartmentId> $departments
     */
    private function open(AskQuestion $question, string $text, array $departments): OpenedAnswer
    {
        $owner = new ConversationOwnerId($question->actor->userId);
        $now = $this->clock->now();

        $this->conversations->lockNewAnswers($owner);
        $this->conversations->failStaleAnswers($owner, $now->modify(\sprintf('-%d seconds', self::STALE_AFTER_SECONDS)));
        if ($this->conversations->hasAnswerInProgress($owner)) {
            throw AnswerInProgress::create();
        }

        $previous = [];
        if (null === $question->conversationId) {
            $conversation = Conversation::start(new ConversationId($this->ids->next()), $owner, $text, $now);
        } else {
            $conversation = $this->access->ownedBy($question->actor, $question->conversationId);
            $previous = $this->conversations->lastMessages($conversation->id(), $owner, ChatHistory::MESSAGES);
            $conversation->recordActivity($now);
        }

        $questionMessage = Message::question(new MessageId($this->ids->next()), $conversation->id(), $text, $now);
        $answer = Message::startAnswer(new MessageId($this->ids->next()), $conversation->id(), $now);
        $this->conversations->save($conversation);
        $this->conversations->saveMessage($questionMessage);
        $this->conversations->saveMessage($answer);

        return new OpenedAnswer(
            $question->actor,
            $text,
            $conversation->title(),
            $questionMessage->id()->value,
            $answer,
            ChatHistory::from($previous, $departments),
        );
    }

    /**
     * @param list<SourceDepartmentId> $departments
     *
     * @return \Generator<int, ChatEvent, void, void>
     */
    private function answer(OpenedAnswer $opened, array $departments, AbortSignal $signal): \Generator
    {
        $isClosed = false;
        $raw = '';
        $sources = [];
        $startedAt = hrtime(true);

        try {
            yield new AnswerStarted($opened->conversationId(), $opened->conversationTitle, $opened->questionId, $opened->message->id()->value);

            $retrieval = $this->retriever->retrieve(new SearchQuery($opened->history->searchText($opened->question), $departments));
            $prompt = null;
            $failure = null;
            if ($this->relevance->isAnswerable($retrieval->chunks)) {
                try {
                    $prompt = $this->prompts->build($opened->question, $retrieval->chunks, $opened->history->turns);
                    $sources = $prompt->sources;
                } catch (PromptDoesNotFit) {
                    $failure = ChatFailure::Rejected;
                }
            }

            $isOpen = $this->transactions->run(fn (): bool => $this->recordRetrieval($opened, $departments, $retrieval, $prompt, $failure));
            $isClosed = !$isOpen || null === $prompt;
            if (!$isOpen) {
                yield new AnswerDiscarded();

                return;
            }
            yield new SourcesFound(self::sourceViews($sources), $retrieval->lexicalOnly);
            if (null !== $failure) {
                yield new AnswerFailed($failure, []);

                return;
            }
            if (null === $prompt) {
                yield $this->finished($opened->message, $sources);

                return;
            }

            $startedAt = hrtime(true);
            $now = $this->clock->now();
            $this->conversations->recordHeartbeat($opened->message->id(), $now);
            $deadline = $now->modify(\sprintf('+%d seconds', self::MAX_GENERATION_SECONDS));
            $nextHeartbeat = $now->modify(\sprintf('+%d seconds', self::HEARTBEAT_SECONDS));
            try {
                $stream = $this->model->stream($prompt->messages, $signal);
                foreach ($stream as $text) {
                    // PostgreSQL no admite el carácter nulo en un texto.
                    $text = str_replace("\0", '', $text);
                    $raw .= $text;
                    yield '' === $text ? new Heartbeat() : new AnswerText($text);
                    $now = $this->clock->now();
                    if ($now >= $deadline) {
                        $signal->abort();
                    }
                    if ($now >= $nextHeartbeat) {
                        $this->conversations->recordHeartbeat($opened->message->id(), $now);
                        $nextHeartbeat = $now->modify(\sprintf('+%d seconds', self::HEARTBEAT_SECONDS));
                    }
                }
                $metrics = $stream->getReturn();
            } catch (ChatModelUnavailable $e) {
                $isSaved = $this->fail($opened, $sources, $e->reason, self::elapsedMs($startedAt));
                $isClosed = true;
                yield $isSaved ? new AnswerFailed($e->reason, self::sourceViews($sources)) : new AnswerDiscarded();

                return;
            }

            $isSaved = null === $metrics
                ? $this->interrupt($opened, $raw, $sources, self::elapsedMs($startedAt))
                : $this->complete($opened, $raw, $sources, $metrics);
            $isClosed = true;
            yield $isSaved ? $this->finished($opened->message, $sources, true === $metrics?->truncated) : new AnswerDiscarded();
        } catch (\Throwable $e) {
            if (!$isClosed) {
                $isClosed = true;
                $this->conversations->failOpenAnswer($opened->message->id());
            }

            throw $e;
        } finally {
            // Solo llega abierta si quien itera ha abandonado el generador.
            if (!$isClosed) {
                $this->interrupt($opened, $raw, $sources, self::elapsedMs($startedAt));
            }
        }
    }

    /**
     * Guarda los departamentos de las fuentes antes de llamar al modelo y
     * cierra la respuesta si no hay prompt que enviarle. False si la respuesta
     * ya no está en curso.
     *
     * @param list<SourceDepartmentId> $departments
     */
    private function recordRetrieval(OpenedAnswer $opened, array $departments, Retrieval $retrieval, ?GroundedPrompt $prompt, ?ChatFailure $failure): bool
    {
        $answer = $opened->message;
        if (!$this->conversations->lockOpenAnswer($answer->id())) {
            $this->publishAnswered($opened, KnowledgeAnswered::DISCARDED);

            return false;
        }

        $answer->recordRetrieval($prompt?->departmentIds() ?? [], $retrieval->durationMs);
        $sources = $prompt->sources ?? [];
        $this->events->publish(new KnowledgeQueried(
            $opened->actor,
            $opened->conversationId(),
            $answer->id()->value,
            $opened->question,
            array_map(static fn (SourceDepartmentId $id): string => $id->value, $departments),
            array_values(array_unique(array_map(static fn (RetrievedChunk $chunk): string => $chunk->documentId->value, $sources))),
            \count($sources),
            array_reduce($retrieval->chunks, static fn (?float $top, RetrievedChunk $chunk): ?float => max($top, $chunk->similarity)),
            $retrieval->lexicalOnly,
            $retrieval->durationMs,
            $this->clock->now(),
        ));

        if (null !== $failure) {
            $answer->fail();
            $this->publishAnswered($opened, $answer->status()->value, failure: $failure);
        } elseif (null === $prompt) {
            $answer->refuse();
            $this->publishAnswered($opened, $answer->status()->value);
        }
        $this->conversations->saveMessage($answer);

        return true;
    }

    /**
     * @param array<int, RetrievedChunk> $sources
     */
    private function complete(OpenedAnswer $opened, string $raw, array $sources, CompletionMetrics $metrics): bool
    {
        $validated = $this->citations->validate($raw, $sources);

        return $this->close(
            $opened,
            function (Message $answer) use ($validated, $metrics): void {
                if ($validated->isRefusal()) {
                    $answer->refuse($this->model->model(), $metrics->durationMs);
                } else {
                    $answer->complete($validated->content, $validated->citations, $this->model->model(), $metrics->durationMs);
                }
            },
            $metrics->durationMs,
            $validated,
            $sources,
            $metrics,
        );
    }

    /**
     * @param array<int, RetrievedChunk> $sources
     */
    private function interrupt(OpenedAnswer $opened, string $raw, array $sources, int $elapsedMs): bool
    {
        $validated = $this->citations->partial($raw, $sources);

        return $this->close(
            $opened,
            fn (Message $answer) => $answer->interrupt($validated->content, $validated->citations, $this->model->model(), $elapsedMs),
            $elapsedMs,
            $validated,
            $sources,
        );
    }

    /**
     * @param array<int, RetrievedChunk> $sources
     */
    private function fail(OpenedAnswer $opened, array $sources, ChatFailure $reason, int $elapsedMs): bool
    {
        $found = array_map(static fn (int $number, RetrievedChunk $chunk): Citation => Citation::fromChunk($number, $chunk), array_keys($sources), $sources);

        return $this->close($opened, static fn (Message $answer) => $answer->fail($found), $elapsedMs, failure: $reason);
    }

    /**
     * Devuelve false, sin guardar nada, si la respuesta ya no está en curso.
     *
     * @param \Closure(Message): void   $transition
     * @param array<int, RetrievedChunk> $sources
     */
    private function close(
        OpenedAnswer $opened,
        \Closure $transition,
        int $generationMs,
        ?ValidatedAnswer $validated = null,
        array $sources = [],
        ?CompletionMetrics $metrics = null,
        ?ChatFailure $failure = null,
    ): bool {
        return $this->transactions->run(function () use ($opened, $transition, $generationMs, $validated, $sources, $metrics, $failure): bool {
            $isOpen = $this->conversations->lockOpenAnswer($opened->message->id());
            if ($isOpen) {
                $transition($opened->message);
                $this->conversations->saveMessage($opened->message);
            }
            $this->publishAnswered(
                $opened,
                $isOpen ? $opened->message->status()->value : KnowledgeAnswered::DISCARDED,
                $this->model->model(),
                $generationMs,
                $validated,
                $sources,
                $metrics,
                $failure,
            );

            return $isOpen;
        });
    }

    /**
     * @param array<int, RetrievedChunk> $sources
     */
    private function publishAnswered(
        OpenedAnswer $opened,
        string $outcome,
        ?string $model = null,
        ?int $generationMs = null,
        ?ValidatedAnswer $validated = null,
        array $sources = [],
        ?CompletionMetrics $metrics = null,
        ?ChatFailure $failure = null,
    ): void {
        $citations = $validated->citations ?? [];
        $this->events->publish(new KnowledgeAnswered(
            $opened->actor,
            $opened->conversationId(),
            $opened->message->id()->value,
            $outcome,
            $model,
            \count($citations),
            self::citedDocuments($citations, $sources),
            \count($validated->discarded ?? []),
            $opened->message->retrievalMs(),
            $generationMs,
            $metrics?->promptTokens,
            $metrics?->answerTokens,
            $failure?->value,
            $this->clock->now(),
        ));
    }

    /**
     * @param list<Citation>             $citations
     * @param array<int, RetrievedChunk> $sources
     *
     * @return list<CitedDocument>
     */
    private static function citedDocuments(array $citations, array $sources): array
    {
        $documents = [];
        foreach ($citations as $citation) {
            $documents[$citation->documentId->value] ??= new CitedDocument(
                $citation->documentId->value,
                $sources[$citation->index]->departmentId->value,
                $citation->documentGeneration,
            );
        }

        return array_values($documents);
    }

    /**
     * @param array<int, RetrievedChunk> $sources
     */
    private function finished(Message $answer, array $sources, bool $isTruncated = false): AnswerFinished
    {
        return new AnswerFinished(
            $answer->status(),
            $this->renderer->toHtml($answer->content(), array_column($answer->citations(), 'index')),
            array_map(static fn (Citation $citation): SourceView => SourceView::cited($citation, $sources[$citation->index]->staleWarning), $answer->citations()),
            $isTruncated,
        );
    }

    /**
     * El selector solo puede estrechar los departamentos del usuario.
     *
     * @return list<SourceDepartmentId>
     */
    private static function departments(AskQuestion $question): array
    {
        $selected = $question->departmentIds ?? $question->actor->authorizedDepartmentIds();
        foreach ($selected as $id) {
            if (!$question->actor->hasDepartment($id)) {
                throw AccessDenied::departmentNotAuthorized($question->actor, $id);
            }
        }

        return array_map(static fn (string $id): SourceDepartmentId => new SourceDepartmentId($id), $selected);
    }

    /**
     * Texto que se guarda: con sus saltos de línea, sin otros caracteres de
     * control y con la misma longitud máxima que admite la búsqueda.
     *
     * @param list<SourceDepartmentId> $departments
     */
    private static function questionText(string $question, array $departments): string
    {
        new SearchQuery($question, $departments);

        $text = trim(preg_replace('/(?:(?![\n\t])\p{Cc})+/u', '', $question) ?? '');
        if (mb_strlen($text) > SearchQuery::MAX_LENGTH) {
            throw InvalidSearchQuery::tooLong(mb_strlen($text), SearchQuery::MAX_LENGTH);
        }

        return $text;
    }

    /**
     * @param array<int, RetrievedChunk> $sources
     *
     * @return list<SourceView>
     */
    private static function sourceViews(array $sources): array
    {
        return array_map(SourceView::found(...), array_keys($sources), array_values($sources));
    }

    private static function elapsedMs(int $startedAt): int
    {
        return intdiv(hrtime(true) - $startedAt, 1_000_000);
    }
}
