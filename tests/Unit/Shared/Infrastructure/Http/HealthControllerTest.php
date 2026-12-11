<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Http;

use App\Shared\Infrastructure\Health\HealthCheckInterface;
use App\Shared\Infrastructure\Health\HealthCheckResult;
use App\Shared\Infrastructure\Http\HealthController;
use PHPUnit\Framework\TestCase;

final class HealthControllerTest extends TestCase
{
    public function testAllUpIsOk(): void
    {
        [$status, $body] = self::call(['postgresql' => HealthCheckResult::up(1.0)]);

        self::assertSame(200, $status);
        self::assertSame('ok', $body['status']);
    }

    public function testADegradedCheckIsVisibleButDoesNotFailTheEndpoint(): void
    {
        [$status, $body] = self::call([
            'postgresql' => HealthCheckResult::up(1.0),
            'scheduler' => HealthCheckResult::degraded(0.5, 'sin latido', ['interval_seconds' => 900]),
        ]);

        self::assertSame(200, $status);
        self::assertSame('degraded', $body['status']);
        self::assertSame(['status' => 'degraded', 'latency_ms' => 0.5, 'details' => ['interval_seconds' => 900], 'error' => 'sin latido'], $body['checks']['scheduler']);
    }

    public function testADownCheckFailsTheEndpoint(): void
    {
        [$status, $body] = self::call([
            'postgresql' => HealthCheckResult::down(1.0, 'sin conexión'),
            'scheduler' => HealthCheckResult::degraded(0.5, 'sin latido'),
        ]);

        self::assertSame(503, $status);
        self::assertSame('degraded', $body['status']);
    }

    /**
     * @param array<string, HealthCheckResult> $results
     *
     * @return array{int, array{status: string, checks: array<string, mixed>}}
     */
    private static function call(array $results): array
    {
        $checks = [];
        foreach ($results as $name => $result) {
            $checks[] = new readonly class($name, $result) implements HealthCheckInterface {
                public function __construct(private string $name, private HealthCheckResult $result)
                {
                }

                public function name(): string
                {
                    return $this->name;
                }

                public function check(): HealthCheckResult
                {
                    return $this->result;
                }
            };
        }

        $response = new HealthController($checks)();
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        /** @var array{status: string, checks: array<string, mixed>} $body */
        return [$response->getStatusCode(), $body];
    }
}
