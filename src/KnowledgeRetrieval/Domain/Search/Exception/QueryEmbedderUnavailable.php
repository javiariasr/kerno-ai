<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search\Exception;

/**
 * No hay vector para la pregunta, sea por una caída del servicio o porque el
 * modelo la rechaza. Quien busca puede seguir solo con la parte léxica.
 */
final class QueryEmbedderUnavailable extends \RuntimeException
{
    public static function unreachable(string $detail, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('El servicio de embeddings no está disponible: %s', $detail), 0, $previous);
    }

    public static function timedOut(int $seconds): self
    {
        return new self(\sprintf('El servicio de embeddings no respondió en %d segundos.', $seconds));
    }

    public static function rejected(string $detail): self
    {
        return new self(\sprintf('El modelo de embeddings rechazó la pregunta: %s', $detail));
    }

    public static function invalidResponse(string $detail, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('La respuesta del modelo de embeddings no es válida: %s', $detail), 0, $previous);
    }
}
