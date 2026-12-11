<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

/**
 * up: funciona. down: la dependencia falla y /health responde 503.
 * degraded: funciona con un problema que hay que mirar (p. ej. el
 * scheduler no late): el estado global pasa a degraded pero la respuesta
 * sigue siendo 200, porque la aplicación atiende peticiones.
 */
final readonly class HealthCheckResult
{
    /**
     * @param array<string, scalar|null> $details
     */
    private function __construct(
        public bool $healthy,
        public bool $degraded,
        public float $latencyMs,
        public array $details,
        public ?string $error,
    ) {
    }

    /**
     * @param array<string, scalar|null> $details
     */
    public static function up(float $latencyMs, array $details = []): self
    {
        return new self(true, false, $latencyMs, $details, null);
    }

    /**
     * @param array<string, scalar|null> $details
     */
    public static function degraded(float $latencyMs, string $error, array $details = []): self
    {
        return new self(true, true, $latencyMs, $details, $error);
    }

    public static function down(float $latencyMs, string $error): self
    {
        return new self(false, false, $latencyMs, [], $error);
    }

    /**
     * @return array{status: 'up'|'degraded'|'down', latency_ms: float, details?: array<string, scalar|null>, error?: string}
     */
    public function toArray(): array
    {
        $data = [
            'status' => $this->healthy ? ($this->degraded ? 'degraded' : 'up') : 'down',
            'latency_ms' => round($this->latencyMs, 1),
        ];
        if ([] !== $this->details) {
            $data['details'] = $this->details;
        }
        if (null !== $this->error) {
            $data['error'] = $this->error;
        }

        return $data;
    }
}
