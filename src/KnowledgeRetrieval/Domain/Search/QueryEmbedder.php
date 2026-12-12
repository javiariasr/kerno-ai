<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

use App\KnowledgeRetrieval\Domain\Search\Exception\QueryEmbedderUnavailable;

interface QueryEmbedder
{
    /**
     * Vector de la pregunta, comparable con los de los fragmentos indexados
     * con el mismo modelo. La implementación añade el prefijo que el modelo
     * use para las consultas.
     *
     * @throws QueryEmbedderUnavailable
     */
    public function embedQuery(string $text): QueryEmbedding;
}
