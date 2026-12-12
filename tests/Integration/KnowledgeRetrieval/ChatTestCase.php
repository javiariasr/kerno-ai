<?php

declare(strict_types=1);

namespace App\Tests\Integration\KnowledgeRetrieval;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Domain\User\Role;
use App\KnowledgeRetrieval\Application\Chat\AskQuestion;
use App\KnowledgeRetrieval\Application\Chat\ChatOrchestrator;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerStarted;
use App\KnowledgeRetrieval\Application\Chat\Stream\ChatEvent;
use App\KnowledgeRetrieval\Application\Conversation\ConversationView;
use App\KnowledgeRetrieval\Application\Conversation\GetConversation;
use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use App\Shared\Application\Bus\Command;
use App\Shared\Application\Bus\Query;
use App\Shared\Infrastructure\Bus\MessengerCommandBus;
use App\Shared\Infrastructure\Bus\MessengerQueryBus;
use App\Tests\Support\EventRecorder;
use App\Tests\Support\KnowledgeRetrieval\FakeChatCompletionStream;
use App\Tests\Support\KnowledgeRetrieval\FakeQueryEmbedder;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * El chat completo contra PostgreSQL, con dobles de Ollama. Ana pertenece a
 * comercial y técnico; Admin es ROLE_ADMIN en los dos.
 */
abstract class ChatTestCase extends SearchableChunksTestCase
{
    use ClockSensitiveTrait;

    protected const string ADMIN = '019b1000-0000-7000-8000-0000000000b9';
    protected const string FEE = 'El plan Avanzado de mantenimiento cuesta 520 euros al mes.';
    protected const string QUESTION = '¿Cuánto cuesta el plan Avanzado?';

    protected ChatOrchestrator $chat;
    protected FakeQueryEmbedder $embedder;
    protected FakeChatCompletionStream $model;
    protected EventRecorder $events;
    private MessengerCommandBus $commandBus;
    private MessengerQueryBus $queryBus;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime(self::t1());
        $this->entityManager->persist(self::user(self::ADMIN, 'admin@empresa.es', [], Role::Admin));
        $this->flushAndClear();

        $container = self::getContainer();
        $chat = $container->get('test.chat_orchestrator');
        $embedder = $container->get(FakeQueryEmbedder::class);
        $model = $container->get(FakeChatCompletionStream::class);
        $events = $container->get(EventRecorder::class);
        $commandBus = $container->get('command.bus');
        $queryBus = $container->get('query.bus');
        \assert($chat instanceof ChatOrchestrator && $embedder instanceof FakeQueryEmbedder && $model instanceof FakeChatCompletionStream && $events instanceof EventRecorder);
        \assert($commandBus instanceof MessageBusInterface && $queryBus instanceof MessageBusInterface);
        $this->chat = $chat;
        $this->embedder = $embedder;
        $this->model = $model;
        $this->events = $events;
        $this->commandBus = new MessengerCommandBus($commandBus);
        $this->queryBus = new MessengerQueryBus($queryBus);

        $this->model->willAnswer('Cuesta 520 euros', ' al mes [1].');
    }

    /**
     * @param list<string> $departments
     */
    protected static function ana(array $departments = [self::COMMERCIAL, self::TECHNICAL]): SecurityContext
    {
        return self::context($departments);
    }

    protected static function admin(): SecurityContext
    {
        return SecurityContext::create(self::ADMIN, 'admin@empresa.es', Role::Admin, [self::COMMERCIAL, self::TECHNICAL]);
    }

    /**
     * @param list<string>|null $departmentIds
     *
     * @return \Generator<int, ChatEvent, void, void>
     */
    protected function stream(
        string $question = self::QUESTION,
        ?string $conversationId = null,
        ?SecurityContext $actor = null,
        ?array $departmentIds = null,
        AbortSignal $signal = new AbortSignal(),
    ): \Generator {
        return $this->chat->ask(new AskQuestion($actor ?? self::ana(), $question, $conversationId, $departmentIds), $signal);
    }

    /**
     * Pregunta, recibe la respuesta entera y vacía el identity map.
     *
     * @param list<string>|null $departmentIds
     *
     * @return list<ChatEvent>
     */
    protected function exchange(string $question = self::QUESTION, ?string $conversationId = null, ?SecurityContext $actor = null, ?array $departmentIds = null): array
    {
        $events = iterator_to_array($this->stream($question, $conversationId, $actor, $departmentIds), false);
        $this->flushAndClear();

        return $events;
    }

    /**
     * @param list<ChatEvent> $events
     */
    protected static function conversationOf(array $events): string
    {
        self::assertInstanceOf(AnswerStarted::class, $events[0] ?? null);

        return $events[0]->conversationId;
    }

    protected function conversation(string $id, ?SecurityContext $actor = null): ConversationView
    {
        return $this->ask(new GetConversation($actor ?? self::ana(), $id));
    }

    protected function dispatch(Command $command): void
    {
        $this->commandBus->dispatch($command);
    }

    /**
     * @template T
     *
     * @param Query<T> $query
     *
     * @return T
     */
    protected function ask(Query $query): mixed
    {
        return $this->queryBus->ask($query);
    }
}
