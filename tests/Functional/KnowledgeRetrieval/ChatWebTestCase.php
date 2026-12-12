<?php

declare(strict_types=1);

namespace App\Tests\Functional\KnowledgeRetrieval;

use App\IdentityAccess\Application\User\Command\ReassignUserDepartments;
use App\Tests\Functional\DocumentIngestion\DocumentWebTestCase;
use App\Tests\Support\KnowledgeRetrieval\FakeChatCompletionStream;
use App\Tests\Support\KnowledgeRetrieval\FakeQueryEmbedder;
use Symfony\Component\HttpFoundation\EventStreamResponse;

/**
 * Los documentos de DocumentWebTestCase con un texto conocido y el vector de
 * FakeQueryEmbedder: cualquier pregunta encuentra los del usuario. Ana y
 * Carlos están en COM; Marta y el administrador, en DIR.
 */
abstract class ChatWebTestCase extends DocumentWebTestCase
{
    protected const string QUESTION = '¿Cuánto cuesta el plan Avanzado?';
    protected const string COM_TEXT = 'El plan Avanzado de mantenimiento cuesta 520 euros al mes.';
    protected const string DIR_TEXT = 'Dirección prevé abrir una sede en Lugo.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setChunk(self::COM_DOCUMENT, self::COM_TEXT);
        $this->setChunk(self::DIR_DOCUMENT, self::DIR_TEXT);
        $this->model()->willAnswer('Cuesta 520 euros', ' al mes [1].');
    }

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

    /**
     * Deja un solo fragmento en el documento, con este texto.
     */
    protected function setChunk(string $documentId, string $text): void
    {
        $this->connection()->executeStatement('DELETE FROM document_chunks WHERE document_id = ? AND chunk_index > 0', [$documentId]);
        self::assertSame(1, $this->connection()->executeStatement(
            'UPDATE document_chunks SET content = ?, embedding = ? WHERE document_id = ?',
            [$text, '['.implode(',', [1, ...array_fill(0, 767, 0)]).']', $documentId],
        ));
        $this->connection()->executeStatement("UPDATE documents SET embedding_model = 'nomic-embed-text' WHERE id = ?", [$documentId]);
    }

    protected function addAnaToDir(): void
    {
        $this->dispatch(new ReassignUserDepartments(self::admin(), self::ANA, [self::COM, self::DIR]));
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
