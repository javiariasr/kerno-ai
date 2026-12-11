<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Chunking;

/**
 * Unidad indivisible con la que StructuralChunker llena los fragmentos: un
 * párrafo (o un trozo de uno demasiado largo), un elemento de lista, una
 * tabla o un grupo de filas con su cabecera, o el solapamiento.
 *
 * @internal
 */
final readonly class ChunkBlock
{
    public function __construct(
        public string $text,
        public int $tokens,
        public ?int $page,
        public bool $isTable = false,
        public bool $isOverlap = false,
    ) {
    }
}
