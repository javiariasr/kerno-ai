<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

final class InvalidIndexingResult extends \InvalidArgumentException
{
    public static function noChunks(): self
    {
        return new self('Un documento indexado debe tener al menos un fragmento; sin fragmentos se marca como fallido (empty_content).');
    }

    public static function emptyModel(): self
    {
        return new self('Falta el modelo de embeddings con el que se indexó el documento.');
    }

    public static function invalidPageCount(int $pageCount): self
    {
        return new self(\sprintf('Número de páginas no válido: %d.', $pageCount));
    }
}
