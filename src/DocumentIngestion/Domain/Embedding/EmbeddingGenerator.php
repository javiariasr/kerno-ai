<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Embedding;

use App\DocumentIngestion\Domain\Embedding\Exception\EmbedderUnavailable;
use App\DocumentIngestion\Domain\Embedding\Exception\EmbeddingFailed;

interface EmbeddingGenerator
{
    /**
     * Un vector por texto, en el mismo orden. La implementación divide la
     * lista en lotes y añade el prefijo que necesite el modelo.
     *
     * @param list<string> $texts
     *
     * @return list<Embedding>
     *
     * @throws EmbeddingFailed     el modelo rechaza los textos o la respuesta no es válida: reintentar no sirve
     * @throws EmbedderUnavailable el servicio no responde: se reintenta
     */
    public function embedDocuments(array $texts): array;

    /**
     * Nombre del modelo, que se guarda en cada documento indexado.
     */
    public function model(): string;

    public function dimensions(): int;
}
