<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Infrastructure\Health\HealthCheckInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /health: estado de PostgreSQL (con pgvector), Ollama, docling-serve y
 * el scheduler. 200 si todo responde; 503 si alguna dependencia falla. Un
 * check degraded (sin fallo) pone el estado global en degraded con 200.
 */
#[AsController]
final readonly class HealthController
{
    /**
     * @param iterable<HealthCheckInterface> $checks
     */
    public function __construct(
        #[AutowireIterator(HealthCheckInterface::TAG)]
        private iterable $checks,
    ) {
    }

    #[Route('/health', name: 'shared_health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $results = [];
        $healthy = true;
        $degraded = false;
        foreach ($this->checks as $check) {
            $result = $check->check();
            $results[$check->name()] = $result->toArray();
            $healthy = $healthy && $result->healthy;
            $degraded = $degraded || $result->degraded;
        }

        $response = new JsonResponse(
            ['status' => $healthy && !$degraded ? 'ok' : 'degraded', 'checks' => $results],
            $healthy ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
        );
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
