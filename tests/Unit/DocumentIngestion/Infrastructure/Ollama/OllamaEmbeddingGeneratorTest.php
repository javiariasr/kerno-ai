<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\Ollama;

use App\DocumentIngestion\Domain\Document\FailureReason;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbedderUnavailable;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbeddingFailed;
use App\DocumentIngestion\Infrastructure\Ollama\OllamaEmbeddingGenerator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class OllamaEmbeddingGeneratorTest extends TestCase
{
    private const string BASE_URI = 'http://ollama:11434/';
    private const string FIXTURES = __DIR__.'/../../../../Fixtures/Ollama';
    private const int DIMENSIONS = 768;

    /** @var list<array{url: string, payload: array<mixed>}> */
    private array $requests = [];

    public function testRealResponseGivesOneEmbeddingPerText(): void
    {
        $generator = $this->generator([self::fixture('embed-two.json')]);

        $embeddings = $generator->embedDocuments(['Primer fragmento.', 'Segundo fragmento.']);

        self::assertCount(2, $embeddings);
        self::assertCount(self::DIMENSIONS, $embeddings[0]->values);
        self::assertNotEquals($embeddings[0]->values, $embeddings[1]->values);
        self::assertSame(self::BASE_URI.'api/embed', $this->requests[0]['url']);
        self::assertSame(
            [
                'model' => 'nomic-embed-text',
                'input' => ['search_document: Primer fragmento.', 'search_document: Segundo fragmento.'],
                'truncate' => false,
            ],
            $this->requests[0]['payload'],
        );
    }

    public function testTextsAreSentInBatchesAndKeepTheirOrder(): void
    {
        $texts = array_map(static fn (int $i): string => 'Fragmento '.$i, range(0, 39));
        $generator = $this->generator(null);

        $embeddings = $generator->embedDocuments($texts);

        self::assertSame([16, 16, 8], array_map(static fn (array $request): int => \count(self::inputs($request['payload'])), $this->requests));
        self::assertSame('search_document: Fragmento 16', self::inputs($this->requests[1]['payload'])[0]);
        self::assertCount(40, $embeddings);
        // El generador de respuestas pone en la primera posición el número del fragmento.
        self::assertSame(range(0, 39), array_map(static fn ($embedding): int => (int) $embedding->values[0], $embeddings));
    }

    public function testModelWithoutDocumentPrefix(): void
    {
        $generator = $this->generator(null, model: 'bge-m3');

        $generator->embedDocuments(['Texto.']);

        self::assertSame(['Texto.'], self::inputs($this->requests[0]['payload']));
        self::assertSame('bge-m3', $generator->model());
    }

    public function testModelTagKeepsThePrefix(): void
    {
        $this->generator(null, model: 'nomic-embed-text:latest')->embedDocuments(['Texto.']);

        self::assertSame(['search_document: Texto.'], self::inputs($this->requests[0]['payload']));
    }

    public function testNoTextsMakeNoRequest(): void
    {
        self::assertSame([], $this->generator([])->embedDocuments([]));
        self::assertSame([], $this->requests);
    }

    public function testTextLongerThanTheContextIsPermanent(): void
    {
        $error = $this->embeddingError([self::fixture('error-context-length.json', 400)]);

        self::assertInstanceOf(EmbeddingFailed::class, $error);
        self::assertSame(FailureReason::EmbeddingFailed, $error->reason);
        self::assertStringContainsString('the input length exceeds the context length', $error->getMessage());
    }

    public function testMissingModelIsPermanent(): void
    {
        $error = $this->embeddingError([self::fixture('error-model-not-found.json', 404)]);

        self::assertInstanceOf(EmbeddingFailed::class, $error);
        self::assertStringContainsString("model 'no-existe' not found", $error->getMessage());
    }

    public function testServerErrorIsTransient(): void
    {
        $error = $this->embeddingError([new MockResponse('{"error":"llama runner process has terminated"}', ['http_code' => 500])]);

        self::assertInstanceOf(EmbedderUnavailable::class, $error);
        self::assertSame(FailureReason::ServiceUnavailable, $error->reason);
    }

    public function testConnectionErrorIsTransient(): void
    {
        $error = $this->embeddingError([new MockResponse('', ['error' => 'Connection refused'])]);

        self::assertInstanceOf(EmbedderUnavailable::class, $error);
        self::assertSame(FailureReason::ServiceUnavailable, $error->reason);
    }

    public function testTimeoutIsTransient(): void
    {
        // Un trozo vacío en el cuerpo de MockResponse simula un timeout.
        $error = $this->embeddingError([new MockResponse([''])]);

        self::assertInstanceOf(EmbedderUnavailable::class, $error);
        self::assertSame(FailureReason::Timeout, $error->reason);
        self::assertStringContainsString('120 segundos', $error->getMessage());
    }

    public function testFewerVectorsThanTextsIsPermanent(): void
    {
        $error = $this->embeddingError([self::embeddings([self::vector(1.0)])]);

        self::assertInstanceOf(EmbeddingFailed::class, $error);
        self::assertStringContainsString('Se pidieron 2 vectores y se recibieron 1', $error->getMessage());
    }

    public function testWrongDimensionIsPermanent(): void
    {
        $error = $this->embeddingError([self::embeddings([self::vector(1.0), [0.1, 0.2]])]);

        self::assertInstanceOf(EmbeddingFailed::class, $error);
        self::assertStringContainsString('El vector 1 no es válido', $error->getMessage());
    }

    public function testNonNumericValueIsPermanent(): void
    {
        $vector = self::vector(1.0);
        $vector[5] = 'NaN';

        $error = $this->embeddingError([self::embeddings([self::vector(1.0), $vector])]);

        self::assertInstanceOf(EmbeddingFailed::class, $error);
        self::assertStringContainsString('El valor 5 del vector no es un número finito', $error->getMessage());
    }

    public function testZeroVectorIsPermanent(): void
    {
        $error = $this->embeddingError([self::embeddings([self::vector(1.0), array_fill(0, self::DIMENSIONS, 0)])]);

        self::assertInstanceOf(EmbeddingFailed::class, $error);
    }

    public function testBatchSizeMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new OllamaEmbeddingGenerator(new MockHttpClient(), 'nomic-embed-text', self::DIMENSIONS, 0, 120);
    }

    /**
     * @param list<MockResponse>|null $responses null para responder un vector por texto
     */
    private function generator(?array $responses, string $model = 'nomic-embed-text'): OllamaEmbeddingGenerator
    {
        $offset = 0;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses, &$offset): ResponseInterface {
            \assert(\is_string($options['body']));
            $payload = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);
            \assert(\is_array($payload));
            $this->requests[] = ['url' => $url, 'payload' => $payload];

            if (null === $responses) {
                $vectors = [];
                foreach (self::inputs($payload) as $_) {
                    $vectors[] = self::vector((float) $offset++);
                }

                return self::embeddings($vectors);
            }

            $response = array_shift($responses);
            self::assertNotNull($response, 'Petición no esperada.');

            return $response;
        }, self::BASE_URI);

        return new OllamaEmbeddingGenerator($client, $model, self::DIMENSIONS, 16, 120);
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function embeddingError(array $responses): EmbeddingFailed|EmbedderUnavailable
    {
        try {
            $this->generator($responses)->embedDocuments(['Uno.', 'Dos.']);
        } catch (EmbeddingFailed|EmbedderUnavailable $e) {
            return $e;
        }

        self::fail('Se esperaba un error de embeddings.');
    }

    private static function fixture(string $name, int $status = 200): MockResponse
    {
        $body = file_get_contents(self::FIXTURES.'/'.$name);
        \assert(\is_string($body));

        return new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * @param list<array<mixed>> $vectors
     */
    private static function embeddings(array $vectors): MockResponse
    {
        return new MockResponse(
            (string) json_encode(['model' => 'nomic-embed-text', 'embeddings' => $vectors]),
            ['response_headers' => ['content-type' => 'application/json']],
        );
    }

    /**
     * Vector válido con $first en la primera posición.
     *
     * @return list<mixed>
     */
    private static function vector(float $first): array
    {
        return [$first, ...array_fill(0, self::DIMENSIONS - 1, 0.5)];
    }

    /**
     * @param array<mixed> $payload
     *
     * @return list<string>
     */
    private static function inputs(array $payload): array
    {
        $inputs = $payload['input'] ?? null;
        \assert(\is_array($inputs) && array_is_list($inputs));

        return array_map(static fn (mixed $input): string => \is_string($input) ? $input : '', $inputs);
    }
}
