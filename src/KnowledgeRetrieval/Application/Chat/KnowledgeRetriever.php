<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat;

use App\KnowledgeRetrieval\Domain\Search\Exception\QueryEmbedderUnavailable;
use App\KnowledgeRetrieval\Domain\Search\HybridChunkSearcher;
use App\KnowledgeRetrieval\Domain\Search\QueryEmbedder;
use App\KnowledgeRetrieval\Domain\Search\SearchQuery;

final readonly class KnowledgeRetriever
{
    public function __construct(
        private QueryEmbedder $embedder,
        private HybridChunkSearcher $searcher,
    ) {
    }

    /**
     * Si el servicio de embeddings no responde, busca solo por palabras. Sin
     * similitud, RelevancePolicy solo acepta coincidencias de un código
     * exacto: lo demás acaba en rechazo, con el aviso de búsqueda limitada.
     */
    public function retrieve(SearchQuery $query): Retrieval
    {
        if (!$query->hasAuthorizedDepartments()) {
            return new Retrieval([], false, 0);
        }

        $startedAt = hrtime(true);
        $embedding = null;
        try {
            $embedding = $this->embedder->embedQuery($query->text);
        } catch (QueryEmbedderUnavailable) {
        }
        $chunks = $this->searcher->search($query, $embedding);

        return new Retrieval($chunks, null === $embedding, intdiv(hrtime(true) - $startedAt, 1_000_000));
    }
}
