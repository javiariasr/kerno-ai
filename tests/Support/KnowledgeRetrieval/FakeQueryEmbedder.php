<?php

declare(strict_types=1);

namespace App\Tests\Support\KnowledgeRetrieval;

use App\KnowledgeRetrieval\Domain\Search\Exception\QueryEmbedderUnavailable;
use App\KnowledgeRetrieval\Domain\Search\QueryEmbedder;
use App\KnowledgeRetrieval\Domain\Search\QueryEmbedding;

/**
 * Cualquier pregunta es el primer eje, como en SearchableChunksTestCase.
 */
final class FakeQueryEmbedder implements QueryEmbedder
{
    public bool $isDown = false;

    /** @var list<string> */
    public array $texts = [];

    public function embedQuery(string $text): QueryEmbedding
    {
        $this->texts[] = $text;
        if ($this->isDown) {
            throw QueryEmbedderUnavailable::unreachable('caída simulada');
        }

        return new QueryEmbedding([1.0, ...array_fill(0, 767, 0.0)], 768, 'nomic-embed-text');
    }
}
