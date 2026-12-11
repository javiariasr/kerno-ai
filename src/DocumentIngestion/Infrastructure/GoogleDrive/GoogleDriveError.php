<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\GoogleDrive;

/**
 * Lectura del cuerpo de error de la API de Drive:
 * {"error": {"code", "message", "errors": [{"reason", ...}], "details": [{"reason", ...}]}}.
 */
final readonly class GoogleDriveError
{
    private const int MAX_MESSAGE_LENGTH = 200;

    /**
     * @param list<string> $reasons
     */
    private function __construct(
        public int $status,
        public array $reasons,
        public string $message,
    ) {
    }

    public static function fromResponse(int $status, string $body): self
    {
        $error = self::errorObject($body);
        $message = \is_string($error['message'] ?? null) ? $error['message'] : '';
        // Recortado y en una línea: el mensaje de Google describe el error,
        // nunca contiene credenciales, pero no debe llenar el registro.
        $message = trim(preg_replace('/\s+/u', ' ', mb_substr($message, 0, self::MAX_MESSAGE_LENGTH)) ?? '');

        return new self($status, self::reasonsOf($body), $message);
    }

    /**
     * @return list<string>
     */
    public static function reasonsOf(string $body): array
    {
        $error = self::errorObject($body);
        $reasons = [];
        foreach (['errors', 'details'] as $list) {
            foreach (\is_array($error[$list] ?? null) ? $error[$list] : [] as $item) {
                if (\is_array($item) && \is_string($item['reason'] ?? null)) {
                    $reasons[] = $item['reason'];
                }
            }
        }

        return array_values(array_unique($reasons));
    }

    public function hasReason(string ...$reasons): bool
    {
        return [] !== array_intersect($this->reasons, $reasons);
    }

    public function describe(): string
    {
        $reason = [] === $this->reasons ? '' : ' '.implode(', ', $this->reasons);
        $message = '' === $this->message ? '' : ': '.$this->message;

        return \sprintf('HTTP %d%s%s', $this->status, $reason, $message);
    }

    /**
     * @return array<mixed>
     */
    private static function errorObject(string $body): array
    {
        try {
            $data = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($data) && \is_array($data['error'] ?? null) ? $data['error'] : [];
    }
}
