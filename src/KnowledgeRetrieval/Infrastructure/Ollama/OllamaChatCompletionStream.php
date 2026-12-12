<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ollama;

use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use App\KnowledgeRetrieval\Domain\Completion\ChatCompletionStream;
use App\KnowledgeRetrieval\Domain\Completion\CompletionMetrics;
use App\KnowledgeRetrieval\Domain\Completion\Exception\ChatModelUnavailable;
use App\KnowledgeRetrieval\Domain\Completion\PromptMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Chat con POST /api/chat de Ollama, que responde una línea JSON por trozo.
 *
 * Desconexión del cliente, comprobada con FrankenPHP 1.14 en modo worker y
 * Ollama 0.40:
 *
 * - PHP solo sabe que el navegador cerró la conexión después de escribirle:
 *   connection_aborted() sigue en 0 hasta el siguiente envío. Mientras el
 *   modelo lee el prompt no hay nada que enviar, así que stream() entrega un
 *   trozo vacío por segundo. El controlador escribe entonces un comentario
 *   SSE, consulta connection_aborted() y activa la señal. Sin ese latido, el
 *   corte no se detecta hasta el primer token.
 * - El script no muere al desconectarse el cliente, porque
 *   FrankenPhpWorkerRunner llama a ignore_user_abort(true): se puede guardar
 *   la respuesta parcial.
 * - cancel() cierra la conexión con Ollama, que deja de generar en menos de
 *   un segundo. Si aún está leyendo el prompt, termina antes el lote en curso
 *   (num_batch). Con 512 tokens en una CPU lenta son hasta 20 segundos; con
 *   64, uno o dos, a la misma velocidad.
 */
final readonly class OllamaChatCompletionStream implements ChatCompletionStream
{
    private const float HEARTBEAT_SECONDS = 1.0;

    public function __construct(
        #[Target('ollama.client')]
        private HttpClientInterface $client,
        #[Autowire(env: 'OLLAMA_CHAT_MODEL')]
        private string $model,
        #[Autowire(env: 'int:OLLAMA_CHAT_CONTEXT')]
        private int $contextTokens,
        #[Autowire(env: 'int:OLLAMA_CHAT_MAX_ANSWER')]
        private int $maxAnswerTokens,
        #[Autowire(env: 'int:OLLAMA_CHAT_BATCH')]
        private int $batchTokens,
        #[Autowire(env: 'int:OLLAMA_CHAT_TIMEOUT')]
        private int $timeoutSeconds,
    ) {
    }

    public function model(): string
    {
        return $this->model;
    }

    public function stream(array $messages, AbortSignal $signal): \Generator
    {
        if ($signal->isAborted()) {
            return null;
        }

        $response = null;
        try {
            $response = $this->request($messages);

            return yield from $this->read($response, $signal);
        } catch (ExceptionInterface $e) {
            throw ChatModelUnavailable::unreachable($e->getMessage(), $e);
        } finally {
            // También se ejecuta si quien consume abandona el bucle. Sobre
            // una respuesta terminada no hace nada.
            $response?->cancel();
        }
    }

    /**
     * @param non-empty-list<PromptMessage> $messages
     */
    private function request(array $messages): ResponseInterface
    {
        return $this->client->request('POST', 'api/chat', [
            'json' => [
                'model' => $this->model,
                'messages' => array_map(
                    static fn (PromptMessage $message): array => ['role' => $message->role->value, 'content' => $message->content],
                    $messages,
                ),
                'stream' => true,
                // Por defecto, Ollama recorta en silencio un prompt que no
                // cabe, y con él las instrucciones. Así responde 400.
                'truncate' => false,
                'options' => [
                    'num_ctx' => $this->contextTokens,
                    'num_predict' => $this->maxAnswerTokens,
                    'num_batch' => $this->batchTokens,
                    'temperature' => 0,
                ],
            ],
            // Sin guardar la respuesta en memoria: se consume al llegar.
            'buffer' => false,
        ]);
    }

    /**
     * @return \Generator<int, string, void, CompletionMetrics|null>
     */
    private function read(ResponseInterface $response, AbortSignal $signal): \Generator
    {
        $pending = '';
        $idleSeconds = 0.0;
        $started = false;

        // stream() termina tras un tiempo de espera agotado aunque la
        // respuesta siga abierta: hay que volver a llamarlo para continuar.
        while (true) {
            foreach ($this->client->stream($response, self::HEARTBEAT_SECONDS) as $chunk) {
                if (self::isTimeout($chunk, $started)) {
                    $idleSeconds += self::HEARTBEAT_SECONDS;
                    if ($idleSeconds >= $this->timeoutSeconds) {
                        throw ChatModelUnavailable::timedOut($this->timeoutSeconds);
                    }
                    yield '';
                    if ($signal->isAborted()) {
                        return null;
                    }

                    break;
                }

                $idleSeconds = 0.0;
                if ($chunk->isFirst()) {
                    // Ollama no envía las cabeceras hasta el primer token.
                    // Pedir el estado antes de este punto bloquearía sin latidos.
                    $this->assertSuccessful($response);
                    $started = true;

                    continue;
                }

                // Un trozo de red puede partir una línea, e incluso un
                // carácter: solo se decodifican líneas completas.
                $pending .= $chunk->getContent();
                $lines = explode("\n", $pending);
                $pending = array_pop($lines);
                if ($chunk->isLast()) {
                    $lines[] = $pending;
                }

                foreach ($lines as $line) {
                    if ('' === trim($line)) {
                        continue;
                    }
                    $data = self::decode($line);
                    $text = \is_array($data['message'] ?? null) ? ($data['message']['content'] ?? '') : '';
                    if (\is_string($text) && '' !== $text) {
                        yield $text;
                        if ($signal->isAborted()) {
                            return null;
                        }
                    }
                    if (true === ($data['done'] ?? null)) {
                        return self::metrics($data);
                    }
                }

                if ($chunk->isLast()) {
                    throw ChatModelUnavailable::brokenStream('la conexión se cerró antes de terminar.');
                }
            }
        }
    }

    /**
     * Aquí es donde HttpClient lanza los errores de conexión.
     */
    private static function isTimeout(ChunkInterface $chunk, bool $started): bool
    {
        try {
            return $chunk->isTimeout();
        } catch (TransportExceptionInterface $e) {
            throw $started
                ? ChatModelUnavailable::brokenStream($e->getMessage(), $e)
                : ChatModelUnavailable::unreachable($e->getMessage(), $e);
        }
    }

    private function assertSuccessful(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        if ($status < 400) {
            return;
        }

        $body = '';
        foreach ($this->client->stream($response, self::HEARTBEAT_SECONDS) as $chunk) {
            if ($chunk->isTimeout()) {
                break;
            }
            $body .= $chunk->getContent();
        }
        $detail = \sprintf('HTTP %d: %s', $status, self::errorOf($body));

        throw match (true) {
            404 === $status => ChatModelUnavailable::notInstalled($this->model),
            $status >= 500, 408 === $status, 429 === $status => ChatModelUnavailable::unreachable($detail),
            default => ChatModelUnavailable::rejected($detail),
        };
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $line): array
    {
        try {
            $data = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw ChatModelUnavailable::brokenStream('una línea no es JSON válido.', $e);
        }
        if (!\is_array($data)) {
            throw ChatModelUnavailable::brokenStream('una línea no es un objeto JSON.');
        }
        // Con el 200 ya enviado, Ollama avisa de un fallo con una línea más.
        if (\is_string($data['error'] ?? null)) {
            throw ChatModelUnavailable::brokenStream($data['error']);
        }

        return $data;
    }

    /**
     * @param array<mixed> $data
     */
    private static function metrics(array $data): CompletionMetrics
    {
        $int = static fn (string $key): int => \is_int($data[$key] ?? null) ? $data[$key] : 0;

        return new CompletionMetrics(
            // Ollama lo omite si el prompt entero estaba en su caché.
            $int('prompt_eval_count'),
            $int('eval_count'),
            intdiv($int('total_duration'), 1_000_000),
            'length' === ($data['done_reason'] ?? null),
        );
    }

    private static function errorOf(string $body): string
    {
        $decoded = json_decode($body, true);
        if (\is_array($decoded) && \is_string($decoded['error'] ?? null)) {
            return $decoded['error'];
        }

        return '' === trim($body) ? 'sin detalle' : mb_substr(trim($body), 0, 300);
    }
}
