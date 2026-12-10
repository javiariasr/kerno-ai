<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Ollama: el servidor responde y cuántos modelos tiene descargados.
 */
final readonly class OllamaHealthCheck implements HealthCheckInterface
{
    private const float TIMEOUT_SECONDS = 3.0;

    public function __construct(
        private HttpClientInterface $httpClient,
        #[Autowire(env: 'OLLAMA_BASE_URL')]
        private string $baseUrl,
    ) {
    }

    public function name(): string
    {
        return 'ollama';
    }

    public function check(): HealthCheckResult
    {
        $start = hrtime(true);
        $base = rtrim($this->baseUrl, '/');

        try {
            $version = $this->httpClient
                ->request('GET', $base.'/api/version', ['timeout' => self::TIMEOUT_SECONDS])
                ->toArray();
            $tags = $this->httpClient
                ->request('GET', $base.'/api/tags', ['timeout' => self::TIMEOUT_SECONDS])
                ->toArray();

            $models = \is_array($tags['models'] ?? null) ? \count($tags['models']) : 0;

            return HealthCheckResult::up(self::elapsedMs($start), [
                'version' => \is_string($version['version'] ?? null) ? $version['version'] : null,
                'models' => $models,
            ]);
        } catch (\Throwable $e) {
            return HealthCheckResult::down(self::elapsedMs($start), $e->getMessage());
        }
    }

    private static function elapsedMs(int|float $start): float
    {
        return (hrtime(true) - $start) / 1_000_000;
    }
}
