<?php

declare(strict_types=1);

namespace App\Tests\Functional\KnowledgeRetrieval;

use App\Tests\Support\KnowledgeRetrieval\FakeChatCompletionStream;
use App\Tests\Support\KnowledgeRetrieval\FakeQueryEmbedder;
use Symfony\Component\HttpFoundation\EventStreamResponse;

/**
 * Peticiones al chat y lectura de sus eventos SSE. Para clases derivadas de
 * AdminWebTestCase.
 */
trait ChatRequests
{
    protected const string QUESTION = '¿Cuánto cuesta el plan Avanzado?';

    protected function model(): FakeChatCompletionStream
    {
        $model = self::getContainer()->get(FakeChatCompletionStream::class);
        \assert($model instanceof FakeChatCompletionStream);

        return $model;
    }

    protected function embedder(): FakeQueryEmbedder
    {
        $embedder = self::getContainer()->get(FakeQueryEmbedder::class);
        \assert($embedder instanceof FakeQueryEmbedder);

        return $embedder;
    }

    protected function chatToken(): string
    {
        $crawler = $this->client->request('GET', '/chat');
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('[data-controller=chat-stream]')->attr('data-chat-stream-csrf-token-value');
    }

    /**
     * Pregunta como lo hace chat_stream_controller.js.
     *
     * @param array<string, mixed> $extra
     */
    protected function ask(string $question = self::QUESTION, array $extra = [], ?string $token = null): void
    {
        $token ??= $this->chatToken();
        $this->client->request('POST', '/chat/stream', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'text/event-stream',
            'HTTP_X_CSRF_TOKEN' => $token,
        ], content: json_encode(['question' => $question, ...$extra], \JSON_THROW_ON_ERROR));
    }

    /**
     * Eventos SSE de la última respuesta, sin los comentarios.
     *
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    protected function streamEvents(): array
    {
        self::assertResponseIsSuccessful();
        self::assertInstanceOf(EventStreamResponse::class, $this->client->getResponse());

        $events = [];
        foreach (explode("\n\n", $this->streamBody()) as $block) {
            if (1 !== preg_match('/^event: (.+)\ndata: (.+)$/D', $block, $match)) {
                continue;
            }
            $data = json_decode($match[2], true, 512, \JSON_THROW_ON_ERROR);
            \assert(\is_array($data));
            /* @var array<string, mixed> $data */
            $events[] = ['type' => $match[1], 'data' => $data];
        }

        return $events;
    }

    protected function streamBody(): string
    {
        return $this->client->getInternalResponse()->getContent();
    }

    /**
     * @return array<string, mixed> datos del único evento de este tipo
     */
    protected function streamEvent(string $type): array
    {
        $found = array_values(array_filter($this->streamEvents(), static fn (array $event): bool => $type === $event['type']));
        self::assertCount(1, $found, \sprintf('Se esperaba un evento %s.', $type));

        return $found[0]['data'];
    }

    protected function html(string $eventType): string
    {
        $html = $this->streamEvent($eventType)['html'] ?? null;
        self::assertIsString($html);

        return $html;
    }

    protected function conversationId(): string
    {
        $id = $this->streamEvent('start')['conversationId'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    protected function assertJsonError(int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertSame($code, $data['error'] ?? null);
        self::assertIsString($data['message'] ?? null);
    }

    protected function messageCount(): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM chat_messages');
        self::assertIsInt($count);

        return $count;
    }
}
