<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Index;

use App\DocumentIngestion\Domain\Chunking\Chunk;
use App\DocumentIngestion\Domain\Embedding\Embedding;

final readonly class IndexedChunk
{
    public function __construct(
        public Chunk $chunk,
        public Embedding $embedding,
    ) {
    }
}
