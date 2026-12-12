<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Infrastructure\Ollama;

use App\KnowledgeRetrieval\Domain\Search\Exception\QueryEmbedderUnavailable;
use App\KnowledgeRetrieval\Infrastructure\Ollama\OllamaQueryEmbedder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OllamaQueryEmbedderTest extends TestCase
{
    #[DataProvider('models')]
    public function testSendsTheQuestionWithTheQueryPrefixOfTheModel(string $model, string $expectedInput): void
    {
        $response = new MockResponse('{"embeddings":[[0.1,0.2,0]]}');

        $embedding = self::embedder($response, $model)->embedQuery('¿Cuota?');

        self::assertSame([0.1, 0.2, 0.0], $embedding->values);
        self::assertSame($model, $embedding->model);
        self::assertSame('http://ollama:11434/api/embed', $response->getRequestUrl());
        $body = $response->getRequestOptions()['body'];
        self::assertIsString($body);
        self::assertSame(['model' => $model, 'input' => [$expectedInput], 'truncate' => false], json_decode($body, true));
        self::assertEquals(15, $response->getRequestOptions()['timeout']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function models(): iterable
    {
        yield 'nomic' => ['nomic-embed-text', 'search_query: ¿Cuota?'];
        yield 'nomic con etiqueta' => ['nomic-embed-text:latest', 'search_query: ¿Cuota?'];
        yield 'sin prefijo' => ['bge-m3', '¿Cuota?'];
    }

    #[DataProvider('failures')]
    public function testEveryFailureIsReportedAsUnavailable(MockResponse $response, string $message): void
    {
        $this->expectException(QueryEmbedderUnavailable::class);
        $this->expectExceptionMessage($message);

        self::embedder($response)->embedQuery('¿Cuota?');
    }

    /**
     * @return iterable<string, array{MockResponse, string}>
     */
    public static function failures(): iterable
    {
        yield 'modelo no descargado' => [new MockResponse('{"error":"model not found"}', ['http_code' => 404]), 'HTTP 404: model not found'];
        yield 'error del servidor' => [new MockResponse('', ['http_code' => 500]), 'no está disponible: HTTP 500: sin detalle'];
        yield 'conexión rechazada' => [new MockResponse('', ['error' => 'Connection refused']), 'Connection refused'];
        yield 'sin respuesta a tiempo' => [new MockResponse(['']), '15 segundos'];
        yield 'no es JSON' => [new MockResponse('<html>'), 'no está disponible'];
        yield 'sin vectores' => [new MockResponse('{"embeddings":[]}'), 'exactamente un vector'];
        yield 'dos vectores' => [new MockResponse('{"embeddings":[[1,2,3],[1,2,3]]}'), 'exactamente un vector'];
        yield 'valores no numéricos' => [new MockResponse('{"embeddings":[[1,"a",3]]}'), 'no son números'];
        yield 'otra dimensión' => [new MockResponse('{"embeddings":[[1,2]]}'), '2 dimensiones'];
    }

    private static function embedder(MockResponse $response, string $model = 'nomic-embed-text'): OllamaQueryEmbedder
    {
        return new OllamaQueryEmbedder(new MockHttpClient($response, 'http://ollama:11434/'), $model, 3, 15);
    }
}
