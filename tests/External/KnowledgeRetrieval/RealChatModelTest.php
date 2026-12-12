<?php

declare(strict_types=1);

namespace App\Tests\External\KnowledgeRetrieval;

use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use App\KnowledgeRetrieval\Domain\Completion\CompletionMetrics;
use App\KnowledgeRetrieval\Domain\Grounding\CitationExtractorAndValidator;
use App\KnowledgeRetrieval\Domain\Grounding\GroundedPrompt;
use App\KnowledgeRetrieval\Domain\Grounding\GroundedPromptBuilder;
use App\KnowledgeRetrieval\Domain\Grounding\ValidatedAnswer;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;
use App\KnowledgeRetrieval\Infrastructure\Ollama\OllamaChatCompletionStream;
use App\Tests\Support\KnowledgeRetrieval\RetrievedChunks;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Contra el modelo de chat configurado en .env.local, o en .env si ahí no hay
 * ninguno. Sin GPU tarda varios minutos. Excluido por defecto; se ejecuta con:
 *
 *     docker compose exec app bin/phpunit --group external --filter RealChatModelTest
 */
#[Group('external')]
final class RealChatModelTest extends TestCase
{
    public function testTheAnswerArrivesInPiecesAndCitesTheRightSource(): void
    {
        $prompt = self::prompt('¿Cuánto cuesta al mes el plan Avanzado de mantenimiento?', self::documents());
        $chat = self::chat();

        $pieces = [];
        $heartbeats = 0;
        $firstAt = $lastAt = 0.0;
        $stream = $chat->stream($prompt->messages, new AbortSignal());
        foreach ($stream as $text) {
            if ('' === $text) {
                ++$heartbeats;
                continue;
            }
            $lastAt = microtime(true);
            $firstAt = [] === $pieces ? $lastAt : $firstAt;
            $pieces[] = $text;
        }
        $metrics = $stream->getReturn();
        $raw = implode('', $pieces);
        self::report($chat->model(), $raw, $metrics, $heartbeats, $prompt);

        self::assertGreaterThan(3, \count($pieces), 'La respuesta llegó de una vez.');
        self::assertGreaterThan(0.1, $lastAt - $firstAt, 'Los trozos llegaron todos juntos.');

        self::assertInstanceOf(CompletionMetrics::class, $metrics);
        self::assertFalse($metrics->truncated);
        self::assertGreaterThan(0, $metrics->answerTokens);
        // El presupuesto se calcula con esta estimación: si se quedara corta,
        // el prompt podría no caber.
        self::assertLessThanOrEqual($prompt->estimatedTokens, $metrics->promptTokens);

        $answer = (new CitationExtractorAndValidator())->validate($raw, $prompt->sources);
        self::assertFalse($answer->isRefusal(), $raw);
        self::assertStringContainsString('520', $answer->content);
        $cited = array_map(static fn ($citation): string => $citation->documentTitle, $answer->citations);
        self::assertContains('Tarifas de mantenimiento.pdf', $cited, $raw);
    }

    public function testAQuestionTheSourcesDoNotAnswerEndsInTheRefusal(): void
    {
        $prompt = self::prompt('¿Cuál es el teléfono del servicio de urgencias?', self::documents());
        $chat = self::chat();

        $stream = $chat->stream($prompt->messages, new AbortSignal());
        $raw = implode('', iterator_to_array($stream, false));
        self::report($chat->model(), $raw, $stream->getReturn(), null, $prompt);

        $answer = (new CitationExtractorAndValidator())->validate($raw, $prompt->sources);
        self::assertTrue($answer->isRefusal(), $raw);
        self::assertSame([], $answer->citations);
    }

    public function testACompoundQuestionIsAnsweredPointByPoint(): void
    {
        [$raw, $answer] = self::answer('¿Cuánto cuesta el plan Avanzado y cada cuánto revisa el técnico la instalación?');

        self::assertStringContainsString('520', $answer->content, $raw);
        self::assertMatchesRegularExpression('/seis meses|6 meses/i', $answer->content, $raw);
        self::assertCount(2, $answer->citations, $raw);
    }

    public function testACompoundQuestionSaysWhichPointIsMissing(): void
    {
        [$raw, $answer] = self::answer('¿Cuánto cuesta el plan Avanzado y cuál es el teléfono de urgencias?');

        self::assertStringContainsString('520', $answer->content, $raw);
        self::assertMatchesRegularExpression('/no (?:consta|aparece|figura|se indica|dispongo)/iu', $answer->content, $raw);
    }

    public function testAbortingStopsTheGeneration(): void
    {
        $prompt = self::prompt('Resume con detalle todo lo que dicen las fuentes.', self::documents());
        $signal = new AbortSignal();
        $chat = self::chat();

        $stream = $chat->stream($prompt->messages, $signal);
        $abortedAt = null;
        foreach ($stream as $text) {
            self::assertNull($abortedAt, 'Llegó texto después de cancelar.');
            if ('' !== $text) {
                $signal->abort();
                $abortedAt = microtime(true);
            }
        }

        self::assertNotNull($abortedAt);
        self::assertLessThan(1.0, microtime(true) - $abortedAt);
        self::assertNull($stream->getReturn());
    }

    /**
     * @return array{string, ValidatedAnswer} texto del modelo y respuesta validada
     */
    private static function answer(string $question): array
    {
        $prompt = self::prompt($question, self::documents());
        $chat = self::chat();
        $stream = $chat->stream($prompt->messages, new AbortSignal());
        $raw = implode('', iterator_to_array($stream, false));
        self::report($chat->model(), $raw, $stream->getReturn(), null, $prompt);

        return [$raw, (new CitationExtractorAndValidator())->validate($raw, $prompt->sources)];
    }

    /**
     * @return list<RetrievedChunk>
     */
    private static function documents(): array
    {
        return [
            RetrievedChunks::chunk(
                'El técnico revisa la instalación cada seis meses y entrega un informe firmado al cliente.',
                title: 'Procedimiento de revisión.docx',
                format: 'docx',
                page: null,
                section: 'Revisiones',
            ),
            RetrievedChunks::chunk(
                "| Plan | Cuota mensual |\n|---|---|\n| Básico | 310 euros |\n| Avanzado | 520 euros |",
                title: 'Tarifas de mantenimiento.pdf',
                page: 3,
                section: 'Planes',
            ),
        ];
    }

    /**
     * @param list<RetrievedChunk> $chunks
     */
    private static function prompt(string $question, array $chunks): GroundedPrompt
    {
        return (new GroundedPromptBuilder(
            (int) self::setting('OLLAMA_CHAT_CONTEXT'),
            (int) self::setting('OLLAMA_CHAT_MAX_ANSWER'),
            (int) self::setting('CHAT_MAX_SOURCES_TOKENS'),
        ))->build($question, $chunks);
    }

    private static function chat(): OllamaChatCompletionStream
    {
        return new OllamaChatCompletionStream(
            HttpClient::createForBaseUri(self::baseUrl()),
            self::setting('OLLAMA_CHAT_MODEL'),
            (int) self::setting('OLLAMA_CHAT_CONTEXT'),
            (int) self::setting('OLLAMA_CHAT_MAX_ANSWER'),
            (int) self::setting('OLLAMA_CHAT_BATCH'),
            (int) self::setting('OLLAMA_CHAT_TIMEOUT'),
        );
    }

    /**
     * La fija Compose en el contenedor y tiene prioridad sobre los .env.
     */
    private static function baseUrl(): string
    {
        $url = $_SERVER['OLLAMA_BASE_URL'] ?? null;
        self::assertIsString($url);

        return $url;
    }

    private static function report(string $model, string $raw, ?CompletionMetrics $metrics, ?int $heartbeats, GroundedPrompt $prompt): void
    {
        fwrite(\STDERR, \sprintf(
            "\n[%s] prompt %d tokens (estimados %d), respuesta %d, %d ms%s\n%s\n",
            $model,
            $metrics->promptTokens ?? 0,
            $prompt->estimatedTokens,
            $metrics->answerTokens ?? 0,
            $metrics->durationMs ?? 0,
            null === $heartbeats ? '' : \sprintf(', %d latidos', $heartbeats),
            $raw,
        ));
    }

    /**
     * Con APP_ENV=test, Symfony no carga .env.local, que es donde cada equipo
     * elige su modelo. Solo se leen las claves pedidas.
     */
    private static function setting(string $name): string
    {
        $root = \dirname(__DIR__, 3);
        foreach (['.env.local', '.env'] as $file) {
            $path = $root.'/'.$file;
            $values = is_file($path) ? (new Dotenv())->parse((string) file_get_contents($path), $path) : [];
            if (isset($values[$name])) {
                return $values[$name];
            }
        }

        self::fail(\sprintf('Falta %s en .env.', $name));
    }
}
