<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Completion\Exception;

final class ChatModelUnavailable extends \RuntimeException
{
    public static function unreachable(string $detail, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('El modelo de chat no está disponible: %s', $detail), 0, $previous);
    }

    public static function timedOut(int $seconds): self
    {
        return new self(\sprintf('El modelo de chat no respondió en %d segundos.', $seconds));
    }
}
