<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat\Stream;

use App\KnowledgeRetrieval\Application\Chat\SourceView;

final readonly class SourcesFound implements ChatEvent
{
    /**
     * @param list<SourceView> $sources     las que recibe el modelo, con el número con el que las cita; vacía si no bastan para responder
     * @param bool             $lexicalOnly el servicio de embeddings no responde y solo se buscó por palabras: hay que avisar de que puede faltar información
     */
    public function __construct(
        public array $sources,
        public bool $lexicalOnly,
    ) {
    }
}
