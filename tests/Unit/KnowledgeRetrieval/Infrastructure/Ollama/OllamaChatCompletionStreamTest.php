<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Infrastructure\Ollama;

use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use App\KnowledgeRetrieval\Domain\Completion\ChatFailure;
use App\KnowledgeRetrieval\Domain\Completion\CompletionMetrics;
use App\KnowledgeRetrieval\Domain\Completion\Exception\ChatModelUnavailable;
use App\KnowledgeRetrieval\Domain\Completion\PromptMessage;
use App\KnowledgeRetrieval\Domain\Completion\PromptRole;
use App\KnowledgeRetrieval\Infrastructure\Ollama\OllamaChatCompletionStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Un elemento vacío en el cuerpo de MockResponse simula un segundo sin
 * recibir nada.
 */
final class OllamaChatCompletionStreamTest extends TestCase
{
    private const string DONE = '{"message":{"role":"assistant","content":""},"done":true,"done_reason":"stop","total_duration":2500000000,"prompt_eval_count":320,"eval_count":12}'."\n";

    public function testSendsTheMessagesAndTheLimits(): void
    {
        $response = new MockResponse([self::token('Hola'), self::DONE]);

        iterator_to_array(self::chat($response)->stream([
            new PromptMessage(PromptRole::System, 'Reglas.'),
            new PromptMessage(PromptRole::User, '¿Cuota?'),
        ], new AbortSignal()));

        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame('http://ollama:11434/api/chat', $response->getRequestUrl());
        $body = $response->getRequestOptions()['body'];
        self::assertIsString($body);
        self::assertSame([
            'model' => 'granite4:3b',
            'messages' => [['role' => 'system', 'content' => 'Reglas.'], ['role' => 'user', 'content' => '¿Cuota?']],
            'stream' => true,
            'truncate' => false,
            'options' => ['num_ctx' => 8192, 'num_predict' => 1024, 'num_batch' => 64, 'temperature' => 0],
        ], json_decode($body, true));
    }

    public function testDeliversTheTextAndReturnsTheMetrics(): void
    {
        $stream = self::stream(new MockResponse([self::token('Son '), self::token('450 €').self::token(' [1].'), self::DONE]));

        self::assertSame(['Son ', '450 €', ' [1].'], iterator_to_array($stream, false));
        self::assertEquals(new CompletionMetrics(320, 12, 2500, false), $stream->getReturn());
    }

    /**
     * La red puede cortar en cualquier byte, también dentro de «ñ» o «€».
     *
     * @param positive-int $size
     */
    #[DataProvider('sizes')]
    public function testLinesSplitAtAnyByte(int $size): void
    {
        $body = self::token('Año ')."\n".self::token('🙂 450 € ').self::token("línea\nnueva").self::DONE;

        $stream = self::stream(new MockResponse(str_split($body, $size)));

        self::assertSame("Año 🙂 450 € línea\nnueva", implode('', iterator_to_array($stream, false)));
        self::assertInstanceOf(CompletionMetrics::class, $stream->getReturn());
    }

    /**
     * @return iterable<string, array{positive-int}>
     */
    public static function sizes(): iterable
    {
        foreach ([1, 2, 3, 7, 50] as $size) {
            yield $size.' bytes' => [$size];
        }
    }

    public function testLastLineMayLackItsNewline(): void
    {
        $stream = self::stream(new MockResponse([self::token('Sí'), rtrim(self::DONE)]));

        self::assertSame(['Sí'], iterator_to_array($stream, false));
        self::assertInstanceOf(CompletionMetrics::class, $stream->getReturn());
    }

    public function testAnswerCutByTheTokenLimitIsMarked(): void
    {
        $stream = self::stream(new MockResponse([self::token('Sí'), str_replace('"stop"', '"length"', self::DONE)]));
        iterator_to_array($stream, false);

        self::assertTrue($stream->getReturn()?->truncated);
    }

    public function testSilenceGivesEmptyChunksAndTheAnswerContinues(): void
    {
        $stream = self::stream(new MockResponse(['', '', self::token('Son '), '', self::token('450'), self::DONE]));

        self::assertSame(['', '', 'Son ', '', '450'], iterator_to_array($stream, false));
    }

    public function testAbortMidStreamCancelsTheRequest(): void
    {
        $response = new MockResponse([self::token('uno '), self::token('dos '), self::token('tres '), self::DONE]);
        $client = new MockHttpClient($response, 'http://ollama:11434/');
        $signal = new AbortSignal();
        $stream = self::chat($client)->stream([new PromptMessage(PromptRole::User, 'Hola')], $signal);

        $received = [];
        foreach ($stream as $text) {
            $received[] = $text;
            if (2 === \count($received)) {
                $signal->abort();
            }
        }

        self::assertSame(['uno ', 'dos '], $received);
        self::assertNull($stream->getReturn());
    }

    public function testAbortWhileTheModelReadsThePrompt(): void
    {
        $signal = new AbortSignal();
        $stream = self::chat(new MockResponse(['', '', self::token('tarde'), self::DONE]))->stream([new PromptMessage(PromptRole::User, 'Hola')], $signal);

        self::assertSame('', $stream->current());
        $signal->abort();
        $stream->next();

        self::assertFalse($stream->valid());
        self::assertNull($stream->getReturn());
    }

    /**
     * Lo que hace EventStreamResponse al detectar el corte: deja de iterar.
     */
    public function testTheRequestIsCancelledInBothWaysOfStopping(): void
    {
        foreach (['señal', 'abandono'] as $way) {
            $client = new CancelSpyClient(new MockHttpClient(new MockResponse([self::token('uno '), self::token('dos '), self::DONE]), 'http://ollama:11434/'));
            $signal = new AbortSignal();
            $stream = self::chat($client)->stream([new PromptMessage(PromptRole::User, 'Hola')], $signal);
            $stream->current();
            self::assertSame(0, $client->cancellations(), $way);

            if ('señal' === $way) {
                $signal->abort();
                $stream->next();
            }
            unset($stream);

            self::assertSame(1, $client->cancellations(), $way);
        }
    }

    public function testAbortedBeforeStartingMakesNoRequest(): void
    {
        $client = new MockHttpClient([], 'http://ollama:11434/');
        $signal = new AbortSignal();
        $signal->abort();

        self::assertSame([], iterator_to_array(self::chat($client)->stream([new PromptMessage(PromptRole::User, 'Hola')], $signal)));
        self::assertSame(0, $client->getRequestsCount());
    }

    #[DataProvider('failures')]
    public function testFailuresAreTyped(MockResponse $response, ChatFailure $reason, string $message, string $delivered = ''): void
    {
        $received = '';
        try {
            foreach (self::stream($response) as $text) {
                $received .= $text;
            }
            self::fail('Se esperaba ChatModelUnavailable.');
        } catch (ChatModelUnavailable $e) {
            self::assertSame($reason, $e->reason);
            self::assertStringContainsString($message, $e->getMessage());
            self::assertSame($delivered, $received);
        }
    }

    /**
     * @return iterable<string, array{0: MockResponse, 1: ChatFailure, 2: string, 3?: string}>
     */
    public static function failures(): iterable
    {
        yield 'conexión rechazada' => [new MockResponse('', ['error' => 'Connection refused']), ChatFailure::Unreachable, 'Connection refused'];
        yield 'error 500' => [new MockResponse('{"error":"llama runner terminated"}', ['http_code' => 500]), ChatFailure::Unreachable, 'HTTP 500: llama runner terminated'];
        yield 'error 503 sin cuerpo' => [new MockResponse('', ['http_code' => 503]), ChatFailure::Unreachable, 'HTTP 503: sin detalle'];
        yield 'modelo no descargado' => [new MockResponse('{"error":"model not found"}', ['http_code' => 404]), ChatFailure::ModelNotInstalled, '"granite4:3b" no está descargado'];
        yield 'prompt demasiado largo' => [new MockResponse('{"error":"exceeds the available context size"}', ['http_code' => 400]), ChatFailure::Rejected, 'exceeds the available context size'];
        yield 'sin respuesta a tiempo' => [new MockResponse(array_fill(0, 10, '')), ChatFailure::TimedOut, '5 segundos'];
        yield 'callado a mitad' => [new MockResponse([self::token('Son '), ...array_fill(0, 10, '')]), ChatFailure::TimedOut, '5 segundos', 'Son '];
        yield 'conexión perdida a mitad' => [new MockResponse((static function (): iterable {
            yield self::token('Son ');
            throw new TransportException('Connection reset');
        })()), ChatFailure::BrokenStream, 'Connection reset', 'Son '];
        yield 'termina sin «done»' => [new MockResponse([self::token('Son ')]), ChatFailure::BrokenStream, 'antes de terminar', 'Son '];
        yield 'error dentro del stream' => [new MockResponse([self::token('Son '), '{"error":"out of memory"}'."\n"]), ChatFailure::BrokenStream, 'out of memory', 'Son '];
        yield 'línea que no es JSON' => [new MockResponse(["<html>\n"]), ChatFailure::BrokenStream, 'no es JSON'];
    }

    public function testSilenceOnlyCountsWhileConsecutive(): void
    {
        $four = array_fill(0, 4, '');
        $stream = self::stream(new MockResponse([...$four, self::token('a'), ...$four, self::token('b'), ...$four, self::DONE]));

        self::assertSame('ab', implode('', iterator_to_array($stream, false)));
    }

    /**
     * @return \Generator<int, string, void, CompletionMetrics|null>
     */
    private static function stream(MockResponse $response): \Generator
    {
        return self::chat($response)->stream([new PromptMessage(PromptRole::User, 'Hola')], new AbortSignal());
    }

    private static function chat(MockResponse|MockHttpClient|CancelSpyClient $client): OllamaChatCompletionStream
    {
        if ($client instanceof MockResponse) {
            $client = new MockHttpClient($client, 'http://ollama:11434/');
        }

        return new OllamaChatCompletionStream($client, 'granite4:3b', 8192, 1024, 64, 5);
    }

    private static function token(string $text): string
    {
        return json_encode(['message' => ['role' => 'assistant', 'content' => $text], 'done' => false], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)."\n";
    }
}
