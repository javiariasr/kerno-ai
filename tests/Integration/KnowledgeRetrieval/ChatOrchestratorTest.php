<?php

declare(strict_types=1);

namespace App\Tests\Integration\KnowledgeRetrieval;

use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerDiscarded;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerFailed;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerFinished;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerStarted;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerText;
use App\KnowledgeRetrieval\Application\Chat\Stream\Heartbeat;
use App\KnowledgeRetrieval\Application\Chat\Stream\SourcesFound;
use App\KnowledgeRetrieval\Application\Conversation\DeleteConversation;
use App\KnowledgeRetrieval\Application\Event\CitedDocument;
use App\KnowledgeRetrieval\Application\Event\KnowledgeAnswered;
use App\KnowledgeRetrieval\Application\Event\KnowledgeQueried;
use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use App\KnowledgeRetrieval\Domain\Completion\ChatFailure;
use App\KnowledgeRetrieval\Domain\Completion\Exception\ChatModelUnavailable;
use App\KnowledgeRetrieval\Domain\Completion\PromptRole;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\AnswerInProgress;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\ConversationNotFound;
use App\KnowledgeRetrieval\Domain\Conversation\MessageStatus;
use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidSearchQuery;
use App\KnowledgeRetrieval\Domain\Search\RelevancePolicy;
use App\KnowledgeRetrieval\Infrastructure\Ui\AbandonedAnswerCloser;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;

final class ChatOrchestratorTest extends ChatTestCase
{
    private const string BADGE = '<button type="button" class="citation" data-action="citations#show" data-citations-number-param="1" aria-label="Ver la fuente 1">[1]</button>';

    // Respuesta completa

    public function testAnswersWithCitationsAndStoresTheMetrics(): void
    {
        $this->indexFee();
        $this->model->willAnswer('', '**Cuesta** 520 euros', ' [1] <script>alert(1)</script> [7].');

        $events = $this->exchange("  ¿Cuánto cuesta\nel plan Avanzado?  ");

        self::assertSame(
            [AnswerStarted::class, SourcesFound::class, Heartbeat::class, AnswerText::class, AnswerText::class, AnswerFinished::class],
            array_map(get_class(...), $events),
        );
        [$started, $found, , , , $finished] = $events;
        self::assertInstanceOf(AnswerStarted::class, $started);
        self::assertSame(self::QUESTION, $started->conversationTitle);
        self::assertInstanceOf(SourcesFound::class, $found);
        self::assertFalse($found->lexicalOnly);
        self::assertSame([1, 'Tarifas.pdf', 'Página 4', self::FEE], [$found->sources[0]->index, $found->sources[0]->title, $found->sources[0]->location, $found->sources[0]->excerpt]);
        self::assertInstanceOf(AnswerFinished::class, $finished);
        self::assertSame(MessageStatus::Completed, $finished->status);
        self::assertSame('<p><strong>Cuesta</strong> 520 euros '.self::BADGE.' &lt;script&gt;alert(1)&lt;/script&gt;.</p>', $finished->html);
        self::assertFalse($finished->isTruncated);

        $messages = $this->conversation($started->conversationId)->messages;
        self::assertCount(2, $messages);
        self::assertSame([$started->questionId, "¿Cuánto cuesta\nel plan Avanzado?"], [$messages[0]->id, $messages[0]->text]);
        self::assertSame([$started->answerId, MessageStatus::Completed, $finished->html], [$messages[1]->id, $messages[1]->status, $messages[1]->html]);
        self::assertSame(['modelo-de-prueba', 678], [$messages[1]->model, $messages[1]->generationMs]);
        self::assertNotNull($messages[1]->retrievalMs);
        self::assertSame(self::FEE, $messages[1]->sources[0]->excerpt);
        self::assertSame(self::DOC, $messages[1]->sources[0]->documentId);
    }

    public function testPublishesWhatTheAuditNeeds(): void
    {
        $this->indexFee();
        $this->model->willAnswer('Cuesta 520 euros [1][9].');

        $this->exchange(departmentIds: [self::COMMERCIAL]);

        $queried = $this->events->single(KnowledgeQueried::class);
        self::assertSame([self::UPLOADER, self::QUESTION], [$queried->actor->userId, $queried->question]);
        self::assertSame([[self::COMMERCIAL], [self::DOC], 1], [$queried->searchedDepartmentIds, $queried->documentIds, $queried->sourceCount]);
        self::assertEqualsWithDelta(0.8, $queried->topSimilarity, 1e-5);

        $answered = $this->events->single(KnowledgeAnswered::class);
        self::assertSame($queried->messageId, $answered->messageId);
        self::assertSame(['completed', 'modelo-de-prueba', 1, 1], [$answered->outcome, $answered->model, $answered->citationCount, $answered->invalidCitations]);
        self::assertEquals([new CitedDocument(self::DOC, self::COMMERCIAL, 1)], $answered->citedDocuments);
        self::assertSame([678, 321, 45, null], [$answered->generationMs, $answered->promptTokens, $answered->answerTokens, $answered->failure]);
    }

    public function testTheSourcesArriveBeforeTheModelIsCalled(): void
    {
        $this->indexFee();

        foreach ($this->stream() as $event) {
            if ($event instanceof SourcesFound) {
                self::assertSame([], $this->model->prompts);
                self::assertCount(1, $this->events->ofType(KnowledgeQueried::class));
            }
        }

        self::assertCount(1, $this->model->prompts);
    }

    public function testNoTransactionIsOpenWhileGenerating(): void
    {
        $this->indexFee();
        // El test ya corre dentro de la transacción de DAMA.
        $outside = $this->connection->getTransactionNestingLevel();
        $levels = [];
        foreach ($this->stream() as $event) {
            $levels[$event::class] = $this->connection->getTransactionNestingLevel();
        }

        self::assertSame([$outside], array_values(array_unique($levels)));
    }

    public function testTruncatedAnswerIsReported(): void
    {
        $this->indexFee();
        $this->model->willBeTruncated();

        $finished = $this->last($this->exchange());

        self::assertInstanceOf(AnswerFinished::class, $finished);
        self::assertTrue($finished->isTruncated);
    }

    // Rechazo

    public function testOutOfDomainQuestionIsRefusedWithoutCallingTheModel(): void
    {
        $this->index([['content' => self::FEE, 'similarity' => 0.5]]);

        $events = $this->exchange('¿Quién ganó el mundial de 1982?');

        self::assertSame([AnswerStarted::class, SourcesFound::class, AnswerFinished::class], array_map(get_class(...), $events));
        self::assertEquals(new SourcesFound([], false), $events[1]);
        self::assertEquals(new AnswerFinished(MessageStatus::Refused, '<p>'.RelevancePolicy::REFUSAL.'</p>', []), $events[2]);
        self::assertSame([], $this->model->prompts);
        self::assertSame(MessageStatus::Refused, $this->conversation(self::conversationOf($events))->messages[1]->status);

        self::assertSame(0, $this->events->single(KnowledgeQueried::class)->sourceCount);
        $answered = $this->events->single(KnowledgeAnswered::class);
        self::assertSame(['refused', null], [$answered->outcome, $answered->model]);
    }

    public function testAnswerWithoutValidCitationsIsStoredAsRefusal(): void
    {
        $this->indexFee();
        $this->model->willAnswer('La capital de Francia es París [8].');

        $events = $this->exchange();

        self::assertEquals(new AnswerFinished(MessageStatus::Refused, '<p>'.RelevancePolicy::REFUSAL.'</p>', []), $this->last($events));
        self::assertStringNotContainsString('París', $this->storedText());
    }

    // Aislamiento por departamento

    public function testOnlySearchesInTheDepartmentsOfTheUser(): void
    {
        $this->index([['content' => self::FEE, 'similarity' => 0.9]], departmentId: self::TECHNICAL);

        self::assertEquals(new SourcesFound([], false), $this->exchange(actor: self::ana([self::COMMERCIAL]))[1]);
        self::assertEquals(new SourcesFound([], false), $this->exchange(departmentIds: [self::COMMERCIAL])[1]);
        self::assertEquals(new SourcesFound([], false), $this->exchange(actor: self::ana([]))[1]);
        self::assertSame([], $this->model->prompts);

        $found = $this->exchange(departmentIds: [self::TECHNICAL])[1];
        self::assertInstanceOf(SourcesFound::class, $found);
        self::assertCount(1, $found->sources);
    }

    public function testCannotSelectADepartmentOfOthers(): void
    {
        $this->assertNothingStored(AccessDenied::class, function (): void {
            $this->stream(actor: self::ana([self::COMMERCIAL]), departmentIds: [self::COMMERCIAL, self::TECHNICAL]);
        });
    }

    // Seguimiento

    public function testFollowUpSearchesWithThePreviousQuestionAndSendsTheTurn(): void
    {
        $this->indexFee();
        $id = self::conversationOf($this->exchange());

        $this->exchange('¿Y el Básico?', $id);

        self::assertSame([self::QUESTION, self::QUESTION.' ¿Y el Básico?'], $this->embedder->texts);
        $prompt = $this->model->prompts[1];
        self::assertSame([PromptRole::System, PromptRole::User, PromptRole::Assistant, PromptRole::User], array_column($prompt, 'role'));
        self::assertSame([self::QUESTION, 'Cuesta 520 euros al mes.'], [$prompt[1]->content, $prompt[2]->content]);
        self::assertStringContainsString('Pregunta: ¿Y el Básico?', $prompt[3]->content);
        self::assertCount(4, $this->conversation($id)->messages);
    }

    public function testRevokedAnswersDoNotReachThePrompt(): void
    {
        $this->index([['content' => 'La clave del servidor es ROJO-99.', 'similarity' => 0.9]], self::OTHER_DOC, self::TECHNICAL, 'Claves.pdf');
        $this->model->willAnswer('La clave es ROJO-99 [1].');
        $id = self::conversationOf($this->exchange('¿Cuál es la clave del servidor?'));
        $this->indexFee();
        $this->model->willAnswer('Cuesta 520 euros [1].');

        $this->exchange('¿Y la cuota?', $id, self::ana([self::COMMERCIAL]));
        self::assertStringNotContainsString('ROJO-99', $this->model->lastPrompt());

        // Autorizado, pero fuera de los departamentos elegidos.
        $this->exchange('¿Y la cuota?', $id, departmentIds: [self::COMMERCIAL]);
        self::assertStringNotContainsString('ROJO-99', $this->model->lastPrompt());

        $this->exchange('¿Y la cuota?', $id);
        self::assertStringContainsString('ROJO-99', $this->model->lastPrompt());
    }

    /**
     * El modelo puede repetir lo que decía un turno anterior: la respuesta
     * nueva queda ligada también a los departamentos de aquel.
     */
    public function testAnswerInheritsTheDepartmentsOfThePreviousTurns(): void
    {
        $this->index([['content' => 'La clave del servidor es ROJO-99.', 'similarity' => 0.9]], self::OTHER_DOC, self::TECHNICAL, 'Claves.pdf');
        $this->model->willAnswer('La clave es ROJO-99 [1].');
        $id = self::conversationOf($this->exchange('¿Cuál es la clave del servidor?'));
        // El documento técnico deja de encontrarse: las fuentes del segundo
        // turno son solo de comercial.
        $this->connection->executeStatement('DELETE FROM document_chunks WHERE document_id = ?', [self::OTHER_DOC]);
        $this->indexFee();
        $this->model->willAnswer('La cuota es 520 euros y la clave, ROJO-99 [1].');
        $this->exchange('¿Y la cuota?', $id);

        $messages = $this->conversation($id, self::ana([self::COMMERCIAL]))->messages;

        self::assertTrue($messages[3]->isHidden);
        self::assertStringNotContainsString('ROJO-99', serialize(array_column($messages, 'html')));
    }

    // Interrupción

    public function testDisconnectionKeepsThePartialText(): void
    {
        $this->indexFee();
        $this->model->willAnswer('Cuesta 520 euros [1]', ' al mes [1', '] y nunca llega');
        $signal = new AbortSignal();

        $events = [];
        foreach ($this->stream(signal: $signal) as $event) {
            $events[] = $event;
            if ($event instanceof AnswerText && ' al mes [1' === $event->text) {
                $signal->abort();
            }
        }
        $this->flushAndClear();

        $finished = $this->last($events);
        self::assertInstanceOf(AnswerFinished::class, $finished);
        self::assertSame([MessageStatus::Interrupted, '<p>Cuesta 520 euros '.self::BADGE.' al mes</p>'], [$finished->status, $finished->html]);
        $answer = $this->conversation(self::conversationOf($events))->messages[1];
        self::assertSame([MessageStatus::Interrupted, $finished->html], [$answer->status, $answer->html]);
        self::assertCount(1, $answer->sources);
        self::assertSame('interrupted', $this->events->single(KnowledgeAnswered::class)->outcome);
    }

    public function testAbandonedGeneratorIsClosedAsInterrupted(): void
    {
        $this->indexFee();
        $this->model->willAnswer('Cuesta', ' 520 euros [1].');

        $stream = $this->stream();
        foreach ($stream as $event) {
            if ($event instanceof AnswerText) {
                break;
            }
        }
        unset($stream);

        self::assertSame(['interrupted' => 'Cuesta'], $this->storedAnswers());
    }

    public function testPartialTextWithoutCitationsIsKept(): void
    {
        $this->indexFee();
        $signal = new AbortSignal();
        foreach ($this->stream(signal: $signal) as $event) {
            if ($event instanceof AnswerText) {
                $signal->abort();
            }
        }

        self::assertSame(['interrupted' => 'Cuesta 520 euros'], $this->storedAnswers());
    }

    public function testGenerationHasAMaximumDuration(): void
    {
        $this->indexFee();
        $this->model->willAnswer('Uno', ' dos', ' tres');

        foreach ($this->stream() as $event) {
            if ($event instanceof AnswerText && ' dos' === $event->text) {
                self::mockTime('+10 minutes');
            }
        }

        self::assertSame(['interrupted' => 'Uno dos'], $this->storedAnswers());
    }

    /**
     * Sin GPU, leer el prompt puede llevar más de un minuto: mientras haya
     * latidos, la respuesta sigue viva por mucho que tarde.
     */
    public function testSlowAnswerIsNotTakenForDead(): void
    {
        $this->indexFee();
        $this->model->willAnswer('', '', '', '', '', '', '', '', 'Cuesta 520 euros al mes [1].');

        $rejected = 0;
        foreach ($this->stream() as $event) {
            if (!$event instanceof Heartbeat) {
                continue;
            }
            self::mockTime('+20 seconds');
            if ($rejected > 0) {
                // Con 20 s ya pasados desde el latido, en otra pestaña.
                try {
                    $this->stream('¿Otra pregunta?');
                    self::fail('La primera sigue viva.');
                } catch (AnswerInProgress) {
                }
            }
            ++$rejected;
        }

        self::assertSame(8, $rejected);
        self::assertSame(['completed' => 'Cuesta 520 euros al mes [1].'], $this->storedAnswers());
    }

    // Fallos

    #[DataProvider('modelFailures')]
    public function testModelFailureKeepsTheSources(ChatFailure $reason, string|\Throwable ...$pieces): void
    {
        $this->indexFee();
        $this->model->willAnswer(...$pieces);

        $events = $this->exchange();

        $failed = $this->last($events);
        self::assertInstanceOf(AnswerFailed::class, $failed);
        self::assertSame([$reason, self::FEE], [$failed->reason, $failed->sources[0]->excerpt]);
        $answer = $this->conversation(self::conversationOf($events))->messages[1];
        self::assertSame([MessageStatus::Failed, '', self::FEE], [$answer->status, $answer->html, $answer->sources[0]->excerpt]);
        $answered = $this->events->single(KnowledgeAnswered::class);
        self::assertSame(['failed', $reason->value], [$answered->outcome, $answered->failure]);

        // Se puede repetir la pregunta en la misma conversación.
        $this->model->willAnswer('Cuesta 520 euros [1].');
        $retry = $this->last($this->exchange(conversationId: self::conversationOf($events)));
        self::assertInstanceOf(AnswerFinished::class, $retry);
        self::assertSame(MessageStatus::Completed, $retry->status);
    }

    /**
     * @return iterable<string, list<ChatFailure|string|\Throwable>>
     */
    public static function modelFailures(): iterable
    {
        yield 'Ollama caído' => [ChatFailure::Unreachable, ChatModelUnavailable::unreachable('conexión rechazada')];
        yield 'sin respuesta a tiempo' => [ChatFailure::TimedOut, '', ChatModelUnavailable::timedOut(120)];
        yield 'cortado a mitad' => [ChatFailure::BrokenStream, 'Cuesta 5', ChatModelUnavailable::brokenStream('cierre inesperado')];
    }

    public function testWithoutEmbeddingsSearchesByWordsAndWarns(): void
    {
        $this->index([['content' => 'La referencia REF-2026/0041 cuesta 520 euros.']]);
        $this->embedder->isDown = true;

        $events = $this->exchange('¿Cuánto cuesta la REF-2026/0041?');

        $found = $events[1];
        self::assertInstanceOf(SourcesFound::class, $found);
        self::assertTrue($found->lexicalOnly);
        self::assertCount(1, $found->sources);
        $finished = $this->last($events);
        self::assertInstanceOf(AnswerFinished::class, $finished);
        self::assertSame(MessageStatus::Completed, $finished->status);
        $queried = $this->events->single(KnowledgeQueried::class);
        self::assertSame([true, null], [$queried->lexicalOnly, $queried->topSimilarity]);
    }

    /**
     * Sin similitud ni código exacto no se sabe si lo encontrado viene a
     * cuento: se rechaza, pero con el aviso.
     */
    public function testWithoutEmbeddingsACommonWordIsNotEnough(): void
    {
        $this->indexFee();
        $this->embedder->isDown = true;

        $events = $this->exchange();

        self::assertEquals(new SourcesFound([], true), $events[1]);
        self::assertSame([], $this->model->prompts);
        self::assertSame(['refused' => RelevancePolicy::REFUSAL], $this->storedAnswers());
    }

    public function testUnexpectedErrorDoesNotLeaveTheAnswerOpen(): void
    {
        $this->indexFee();
        $this->events->failOn(KnowledgeAnswered::class);

        try {
            $this->exchange();
            self::fail('El error debe llegar a quien llama.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Fallo simulado', $e->getMessage());
        }

        self::assertSame(['failed' => ''], $this->storedAnswers());
    }

    public function testWithoutAuditTheSourcesAreNotDelivered(): void
    {
        $this->indexFee();
        $this->events->failOn(KnowledgeQueried::class);

        $received = [];
        try {
            foreach ($this->stream() as $event) {
                $received[] = $event::class;
            }
            self::fail('El error debe llegar a quien llama.');
        } catch (\RuntimeException) {
        }

        self::assertSame([AnswerStarted::class], $received);
        self::assertSame([], $this->model->prompts);
        self::assertSame(['failed' => ''], $this->storedAnswers());
    }

    // Una sola respuesta a la vez

    public function testSecondSimultaneousQuestionIsRejected(): void
    {
        $this->indexFee();
        $first = $this->stream();
        $first->current();

        try {
            $this->stream('¿Otra pregunta?');
            self::fail('Debería rechazar la segunda.');
        } catch (AnswerInProgress) {
        }
        self::assertSame(2, $this->fetchInt('SELECT count(*) FROM chat_messages'));

        // Otro usuario no se ve afectado, y al terminar se puede seguir. Sin
        // exchange(): vaciaría el EntityManager con la primera a medias.
        iterator_to_array($this->stream(actor: self::admin()), false);
        while ($first->valid()) {
            $first->next();
        }
        $this->exchange('¿Otra pregunta?');
        self::assertSame(6, $this->fetchInt('SELECT count(*) FROM chat_messages'));
    }

    /**
     * La comprobación anterior no basta si las dos peticiones llegan a la vez:
     * la segunda debe esperar al bloqueo. La transacción de DAMA mantiene
     * abierta la de apertura, y se mira desde otra conexión.
     */
    public function testOpeningHoldsALockPerUser(): void
    {
        $this->stream()->current();

        $params = $this->connection->getParams();
        $other = new \PDO(
            \sprintf('pgsql:host=%s;port=%d;dbname=%s', $params['host'] ?? '', $params['port'] ?? 5432, $params['dbname'] ?? ''),
            $params['user'] ?? '',
            $params['password'] ?? '',
        );
        $tryLock = static function (string $user) use ($other): mixed {
            $statement = $other->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))');
            $statement->execute(['chat_answer:'.$user]);

            return $statement->fetchColumn();
        };

        self::assertFalse($tryLock(self::UPLOADER));
        self::assertTrue($tryLock(self::ADMIN));
    }

    public function testAnswerOfADeadProcessStopsBlockingTheUser(): void
    {
        $this->indexFee();
        $dead = $this->stream();
        $dead->current();

        self::mockTime('+50 seconds');
        try {
            $this->stream();
            self::fail('Aún puede estar viva.');
        } catch (AnswerInProgress) {
        }

        self::mockTime('+11 seconds');
        $this->exchange();
        self::assertSame(['completed' => 1, 'failed' => 1], $this->connection->fetchAllKeyValue("SELECT status, count(*) FROM chat_messages WHERE role = 'assistant' GROUP BY status ORDER BY status"));

        // Si al final no estaba muerta, no pisa lo que ya se cerró.
        while ($dead->valid()) {
            $last = $dead->current();
            $dead->next();
        }
        self::assertInstanceOf(AnswerDiscarded::class, $last ?? null);
        self::assertSame(1, $this->fetchInt("SELECT count(*) FROM chat_messages WHERE status = 'failed'"));
    }

    /**
     * Lo que se ejecuta al morir PHP; AbandonedAnswerCloserTest prueba que
     * llega a ejecutarse.
     */
    public function testAnswerClosedAfterAFatalErrorStopsBlockingAtOnce(): void
    {
        $this->indexFee();
        $dead = $this->stream();
        $started = $dead->current();
        self::assertInstanceOf(AnswerStarted::class, $started);

        $closer = new AbandonedAnswerCloser($this->connection, new NullLogger());
        $closer->watch($started->answerId);
        $closer->closeAbandoned();

        self::assertSame(['failed' => ''], $this->storedAnswers());
        $this->exchange();
        self::assertSame(1, $this->fetchInt("SELECT count(*) FROM chat_messages WHERE role = 'assistant' AND status = 'completed'"));
        unset($dead);
    }

    public function testDeletingTheConversationWhileAnsweringDiscardsTheAnswer(): void
    {
        $this->indexFee();
        $events = [];
        foreach ($this->stream() as $event) {
            $events[] = $event;
            if ($event instanceof AnswerText && 1 === \count($this->events->ofType(KnowledgeQueried::class)) && 3 === \count($events)) {
                $this->dispatch(new DeleteConversation(self::ana(), self::conversationOf($events)));
            }
        }

        self::assertInstanceOf(AnswerDiscarded::class, $this->last($events));
        self::assertSame(0, $this->fetchInt('SELECT (SELECT count(*) FROM chat_messages) + (SELECT count(*) FROM chat_citations) + (SELECT count(*) FROM chat_conversations)'));
        self::assertSame('discarded', $this->events->single(KnowledgeAnswered::class)->outcome);
    }

    // Errores antes de empezar

    #[DataProvider('invalidQuestions')]
    public function testInvalidQuestionStoresNothing(string $question): void
    {
        $this->assertNothingStored(InvalidSearchQuery::class, function () use ($question): void {
            $this->stream($question);
        });
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQuestions(): iterable
    {
        yield 'vacía' => [" \n "];
        yield 'larga' => [str_repeat('a', 2001)];
        yield 'larga por los espacios' => ['a'.str_repeat(' ', 3000).'b'];
        yield 'no es UTF-8' => ["\xff"];
    }

    public function testControlCharactersAreNotStored(): void
    {
        $this->exchange("¿Cuánto\0 cuesta?\x07");

        self::assertSame('¿Cuánto cuesta?', $this->connection->fetchOne("SELECT content FROM chat_messages WHERE role = 'user'"));
    }

    public function testCannotContinueAConversationOfAnotherUser(): void
    {
        $id = self::conversationOf($this->exchange());

        foreach ([$id, '019b1000-0000-7000-8000-00000000ffff', 'no-es-un-uuid'] as $unknown) {
            try {
                $this->stream(conversationId: $unknown, actor: self::admin());
                self::fail('Debería responder que no existe.');
            } catch (ConversationNotFound $e) {
                self::assertSame(\sprintf('La conversación "%s" no existe.', $unknown), $e->getMessage());
            }
        }
        self::assertSame(2, $this->fetchInt('SELECT count(*) FROM chat_messages'));
    }

    private function indexFee(): void
    {
        $this->index([['content' => self::FEE, 'similarity' => 0.8, 'page' => 4]], fileName: 'Tarifas.pdf');
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    private function assertNothingStored(string $exception, \Closure $operation): void
    {
        try {
            $operation();
            self::fail('Debería fallar antes de devolver el generador.');
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);
        }
        self::assertSame(0, $this->fetchInt('SELECT count(*) FROM chat_conversations'));
    }

    /**
     * @return array<mixed> estado => texto
     */
    private function storedAnswers(): array
    {
        return $this->connection->fetchAllKeyValue("SELECT status, content FROM chat_messages WHERE role = 'assistant'");
    }

    private function storedText(): string
    {
        return json_encode($this->connection->fetchFirstColumn('SELECT content FROM chat_messages'), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @template T
     *
     * @param list<T> $events
     *
     * @return T|null
     */
    private function last(array $events): mixed
    {
        return $events[array_key_last($events) ?? 0] ?? null;
    }
}
