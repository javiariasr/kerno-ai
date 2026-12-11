<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ollama;

use App\DocumentIngestion\Domain\Embedding\Embedding;
use App\DocumentIngestion\Domain\Embedding\EmbeddingGenerator;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbedderUnavailable;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbeddingFailed;
use App\DocumentIngestion\Domain\Embedding\Exception\InvalidEmbedding;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Embeddings de los fragmentos con POST /api/embed de Ollama.
 *
 * truncate=false: si un texto supera el contexto del modelo, Ollama responde
 * 400 en lugar de recortarlo en silencio y generar un vector de un texto
 * distinto al guardado.
 */
final readonly class OllamaEmbeddingGenerator implements EmbeddingGenerator
{
    /**
     * Prefijo de tarea que algunos modelos necesitan para distinguir
     * documentos de consultas. Las consultas (Hito 3) usan el suyo.
     */
    private const array DOCUMENT_PREFIXES = [
        'nomic-embed-text' => 'search_document: ',
    ];

    /** @var positive-int */
    private int $batchSize;

    public function __construct(
        #[Target('ollama.client')]
        private HttpClientInterface $client,
        #[Autowire(env: 'OLLAMA_EMBEDDING_MODEL')]
        private string $model,
        #[Autowire(env: 'int:EMBEDDING_DIMENSIONS')]
        private int $dimensions,
        #[Autowire(env: 'int:EMBEDDING_BATCH_SIZE')]
        int $batchSize,
        #[Autowire(env: 'int:OLLAMA_EMBEDDING_TIMEOUT')]
        private int $timeoutSeconds,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException(\sprintf('EMBEDDING_BATCH_SIZE debe ser al menos 1 y es %d.', $batchSize));
        }
        $this->batchSize = $batchSize;
    }

    public function embedDocuments(array $texts): array
    {
        $prefix = $this->documentPrefix();
        $embeddings = [];

        foreach (array_chunk($texts, $this->batchSize) as $batch) {
            $vectors = $this->embedBatch(array_map(static fn (string $text): string => $prefix.$text, $batch));

            foreach ($vectors as $vector) {
                try {
                    $embeddings[] = new Embedding($vector, $this->dimensions);
                } catch (InvalidEmbedding $e) {
                    throw EmbeddingFailed::invalidVector(\count($embeddings), $e);
                }
            }
        }

        return $embeddings;
    }

    public function model(): string
    {
        return $this->model;
    }

    public function dimensions(): int
    {
        return $this->dimensions;
    }

    /**
     * @param list<string> $inputs
     *
     * @return list<list<float|int>>
     */
    private function embedBatch(array $inputs): array
    {
        try {
            $response = $this->client->request('POST', 'api/embed', [
                'json' => ['model' => $this->model, 'input' => $inputs, 'truncate' => false],
            ]);
            $status = $response->getStatusCode();

            // 400: texto más largo que el contexto. 404: modelo no descargado.
            // Reintentar no cambia ninguno de los dos.
            if ($status >= 400 && $status < 500 && 408 !== $status && 429 !== $status) {
                throw EmbeddingFailed::rejected(\sprintf('HTTP %d: %s', $status, self::errorOf($response->getContent(false))));
            }
            if ($status >= 400) {
                throw EmbedderUnavailable::unreachable(\sprintf('HTTP %d: %s', $status, self::errorOf($response->getContent(false))));
            }

            $data = $response->toArray();
        } catch (TimeoutExceptionInterface) {
            throw EmbedderUnavailable::timedOut($this->timeoutSeconds);
        } catch (ExceptionInterface $e) {
            throw EmbedderUnavailable::unreachable($e->getMessage(), $e);
        }

        $vectors = $data['embeddings'] ?? null;
        if (!\is_array($vectors) || !array_is_list($vectors)) {
            throw EmbeddingFailed::countMismatch(\count($inputs), 0);
        }
        if (\count($vectors) !== \count($inputs)) {
            throw EmbeddingFailed::countMismatch(\count($inputs), \count($vectors));
        }

        $result = [];
        foreach ($vectors as $position => $vector) {
            if (!\is_array($vector) || !array_is_list($vector)) {
                throw EmbeddingFailed::invalidVector($position, InvalidEmbedding::wrongDimensions(0, $this->dimensions));
            }
            foreach ($vector as $index => $value) {
                if (!\is_int($value) && !\is_float($value)) {
                    throw EmbeddingFailed::invalidVector($position, InvalidEmbedding::notFinite($index));
                }
            }
            /** @var list<float|int> $vector */
            $result[] = $vector;
        }

        return $result;
    }

    private function documentPrefix(): string
    {
        // El nombre puede llevar etiqueta: "nomic-embed-text:latest".
        $name = explode(':', $this->model, 2)[0];

        return self::DOCUMENT_PREFIXES[$name] ?? '';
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
