<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Embedding\Exception;

use App\DocumentIngestion\Domain\Document\FailureReason;

/**
 * Fallo transitorio: Messenger reintenta el mensaje. Si se agotan los
 * reintentos, el documento pasa a failed con reason.
 */
final class EmbedderUnavailable extends \RuntimeException
{
    private function __construct(
        string $message,
        public readonly FailureReason $reason,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function unreachable(string $detail, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('El servicio de embeddings no está disponible: %s', $detail), FailureReason::ServiceUnavailable, $previous);
    }

    public static function timedOut(int $seconds): self
    {
        return new self(\sprintf('El servicio de embeddings no respondió en %d segundos.', $seconds), FailureReason::Timeout);
    }
}
