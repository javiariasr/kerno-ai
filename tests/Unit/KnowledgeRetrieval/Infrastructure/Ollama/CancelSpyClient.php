<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Infrastructure\Ollama;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Cuenta las respuestas canceladas: MockResponse solo lo refleja en
 * getInfo('canceled') de la respuesta que recibe el adaptador.
 */
final class CancelSpyClient implements HttpClientInterface
{
    /** @var list<ResponseInterface> */
    private array $responses = [];

    public function __construct(
        private readonly HttpClientInterface $client,
    ) {
    }

    /**
     * @phpstan-impure
     */
    public function cancellations(): int
    {
        return \count(array_filter($this->responses, static fn (ResponseInterface $response): bool => true === $response->getInfo('canceled')));
    }

    /**
     * @param array<mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->responses[] = $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param array<mixed> $options
     */
    public function withOptions(array $options): static
    {
        return $this;
    }
}
