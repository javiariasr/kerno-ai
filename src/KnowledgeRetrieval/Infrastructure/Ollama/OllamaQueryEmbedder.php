<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ollama;

use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidQueryEmbedding;
use App\KnowledgeRetrieval\Domain\Search\Exception\QueryEmbedderUnavailable;
use App\KnowledgeRetrieval\Domain\Search\QueryEmbedder;
use App\KnowledgeRetrieval\Domain\Search\QueryEmbedding;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Embedding de una pregunta con POST /api/embed de Ollama. Usa el mismo
 * modelo que la ingesta (OLLAMA_EMBEDDING_MODEL), pero no su adaptador: un
 * módulo no puede importar las clases de otro (AGENTS.md, sección 3).
 */
final readonly class OllamaQueryEmbedder implements QueryEmbedder
{
    /**
     * Pareja de OllamaEmbeddingGenerator::DOCUMENT_PREFIXES: estos modelos
     * se entrenan con un prefijo para documentos y otro para consultas.
     */
    private const array QUERY_PREFIXES = [
        'nomic-embed-text' => 'search_query: ',
    ];

    public function __construct(
        #[Target('ollama.client')]
        private HttpClientInterface $client,
        #[Autowire(env: 'OLLAMA_EMBEDDING_MODEL')]
        private string $model,
        #[Autowire(env: 'int:EMBEDDING_DIMENSIONS')]
        private int $dimensions,
        #[Autowire(env: 'int:OLLAMA_QUERY_EMBEDDING_TIMEOUT')]
        private int $timeoutSeconds,
    ) {
    }

    public function embedQuery(string $text): QueryEmbedding
    {
        try {
            $response = $this->client->request('POST', 'api/embed', [
                // truncate=false: una pregunta recortada en silencio buscaría otra cosa.
                'json' => ['model' => $this->model, 'input' => [$this->queryPrefix().$text], 'truncate' => false],
                'timeout' => $this->timeoutSeconds,
                'max_duration' => $this->timeoutSeconds,
            ]);
            $status = $response->getStatusCode();

            if ($status >= 400) {
                $detail = \sprintf('HTTP %d: %s', $status, self::errorOf($response->getContent(false)));

                throw $status < 500 && 408 !== $status && 429 !== $status
                    ? QueryEmbedderUnavailable::rejected($detail)
                    : QueryEmbedderUnavailable::unreachable($detail);
            }

            $data = $response->toArray();
        } catch (TimeoutExceptionInterface) {
            throw QueryEmbedderUnavailable::timedOut($this->timeoutSeconds);
        } catch (ExceptionInterface $e) {
            throw QueryEmbedderUnavailable::unreachable($e->getMessage(), $e);
        }

        return $this->toEmbedding($data['embeddings'] ?? null);
    }

    private function toEmbedding(mixed $vectors): QueryEmbedding
    {
        if (!\is_array($vectors) || 1 !== \count($vectors) || !\is_array($vectors[0] ?? null)) {
            throw QueryEmbedderUnavailable::invalidResponse('no contiene exactamente un vector.');
        }

        $values = [];
        foreach ($vectors[0] as $value) {
            if (!\is_int($value) && !\is_float($value)) {
                throw QueryEmbedderUnavailable::invalidResponse('el vector contiene valores que no son números.');
            }
            $values[] = $value;
        }

        try {
            return new QueryEmbedding($values, $this->dimensions, $this->model);
        } catch (InvalidQueryEmbedding $e) {
            throw QueryEmbedderUnavailable::invalidResponse($e->getMessage(), $e);
        }
    }

    private function queryPrefix(): string
    {
        // El nombre puede llevar etiqueta: "nomic-embed-text:latest".
        return self::QUERY_PREFIXES[explode(':', $this->model, 2)[0]] ?? '';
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
