<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * docling-serve: el servidor responde y qué versiones de docling ejecuta.
 */
final readonly class DoclingHealthCheck implements HealthCheckInterface
{
    private const float TIMEOUT_SECONDS = 3.0;

    public function __construct(
        private HttpClientInterface $httpClient,
        #[Autowire(env: 'DOCLING_BASE_URL')]
        private string $baseUrl,
    ) {
    }

    public function name(): string
    {
        return 'docling';
    }

    public function check(): HealthCheckResult
    {
        $start = hrtime(true);
        $base = rtrim($this->baseUrl, '/');

        try {
            $health = $this->httpClient
                ->request('GET', $base.'/health', ['timeout' => self::TIMEOUT_SECONDS])
                ->toArray();
            if ('ok' !== ($health['status'] ?? null)) {
                return HealthCheckResult::down(self::elapsedMs($start), 'docling-serve no informa de estado "ok".');
            }

            $version = $this->httpClient
                ->request('GET', $base.'/version', ['timeout' => self::TIMEOUT_SECONDS])
                ->toArray();

            return HealthCheckResult::up(self::elapsedMs($start), [
                'version' => \is_string($version['docling-serve'] ?? null) ? $version['docling-serve'] : null,
                'docling' => \is_string($version['docling'] ?? null) ? $version['docling'] : null,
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
