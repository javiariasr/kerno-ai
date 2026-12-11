<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Embedding\Exception;

use App\DocumentIngestion\Domain\Document\FailureReason;

/**
 * Fallo permanente: no se reintenta y el documento pasa a failed
 * (embedding_failed).
 */
final class EmbeddingFailed extends \RuntimeException
{
    public readonly FailureReason $reason;

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->reason = FailureReason::EmbeddingFailed;
    }

    public static function rejected(string $detail, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('El modelo de embeddings rechazó los textos: %s', $detail), $previous);
    }

    public static function countMismatch(int $expected, int $actual): self
    {
        return new self(\sprintf('Se pidieron %d vectores y se recibieron %d.', $expected, $actual));
    }

    public static function invalidVector(int $position, InvalidEmbedding $previous): self
    {
        return new self(\sprintf('El vector %d no es válido: %s', $position, $previous->getMessage()), $previous);
    }
}
