<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

final readonly class HealthCheckResult
{
    /**
     * @param array<string, scalar|null> $details
     */
    private function __construct(
        public bool $healthy,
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
        return new self(true, $latencyMs, $details, null);
    }

    public static function down(float $latencyMs, string $error): self
    {
        return new self(false, $latencyMs, [], $error);
    }

    /**
     * @return array{status: 'up'|'down', latency_ms: float, details?: array<string, scalar|null>, error?: string}
     */
    public function toArray(): array
    {
        $data = [
            'status' => $this->healthy ? 'up' : 'down',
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
