<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

/**
 * Búsqueda semántica y léxica, fusionadas por posición (RRF).
 */
interface HybridChunkSearcher
{
    /**
     * Fragmentos de los departamentos autorizados de la consulta, de más a
     * menos relevante y sin textos repetidos. El filtro por departamento se
     * aplica antes de calcular similitudes; sin departamentos, devuelve una
     * lista vacía sin consultar nada.
     *
     * No aplica el umbral de relevancia: eso lo decide RelevancePolicy.
     *
     * @param QueryEmbedding|null $embedding null busca solo por palabras (el
     *                                       servicio de embeddings no responde)
     *
     * @return list<RetrievedChunk>
     */
    public function search(SearchQuery $query, ?QueryEmbedding $embedding): array;
}
