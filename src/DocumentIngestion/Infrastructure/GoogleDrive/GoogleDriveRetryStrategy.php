<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\GoogleDrive;

use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Retry\RetryStrategyInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Reintentos de la API de Drive: errores de red, 429, 5xx y los 403 que
 * Google usa para el límite de peticiones (rateLimitExceeded,
 * userRateLimitExceeded). El resto de 403 son permisos y no se reintentan.
 *
 * Si la respuesta trae Retry-After, RetryableHttpClient espera lo que
 * indica antes de consultar getDelay().
 */
final readonly class GoogleDriveRetryStrategy implements RetryStrategyInterface
{
    public const array RATE_LIMIT_REASONS = ['rateLimitExceeded', 'userRateLimitExceeded'];

    private const int MAX_DELAY_MS = 32_000;

    public function __construct(
        private int $baseDelayMs,
    ) {
    }

    public function shouldRetry(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): ?bool
    {
        if (null !== $exception) {
            return true;
        }

        $status = $context->getStatusCode();
        if (429 === $status || $status >= 500) {
            return true;
        }
        if (403 !== $status) {
            return false;
        }

        // null pide a RetryableHttpClient el cuerpo para leer el motivo.
        return null === $responseContent ? null : [] !== array_intersect(GoogleDriveError::reasonsOf($responseContent), self::RATE_LIMIT_REASONS);
    }

    public function getDelay(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): int
    {
        $retryCount = $context->getInfo('retry_count');
        $attempt = \is_int($retryCount) ? $retryCount : 0;

        return min(self::MAX_DELAY_MS, $this->baseDelayMs * 2 ** $attempt);
    }
}
