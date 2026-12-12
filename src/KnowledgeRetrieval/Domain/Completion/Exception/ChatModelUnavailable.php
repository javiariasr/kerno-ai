<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Completion\Exception;

use App\KnowledgeRetrieval\Domain\Completion\ChatFailure;

/**
 * El modelo no responde o no termina su respuesta. Las fuentes ya están
 * encontradas: se pueden mostrar aunque no haya texto.
 */
final class ChatModelUnavailable extends \RuntimeException
{
    private function __construct(
        string $message,
        public readonly ChatFailure $reason,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function unreachable(string $detail, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('El modelo de chat no está disponible: %s', $detail), ChatFailure::Unreachable, $previous);
    }

    public static function timedOut(int $seconds): self
    {
        return new self(\sprintf('El modelo de chat lleva %d segundos sin responder.', $seconds), ChatFailure::TimedOut);
    }

    public static function notInstalled(string $model): self
    {
        return new self(\sprintf('El modelo de chat "%s" no está descargado en Ollama.', $model), ChatFailure::ModelNotInstalled);
    }

    public static function rejected(string $detail): self
    {
        return new self(\sprintf('El modelo de chat rechazó la petición: %s', $detail), ChatFailure::Rejected);
    }

    public static function brokenStream(string $detail, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('La respuesta del modelo de chat está incompleta: %s', $detail), ChatFailure::BrokenStream, $previous);
    }
}
