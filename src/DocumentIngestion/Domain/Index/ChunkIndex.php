<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Index;

use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentId;

/**
 * Fragmentos vectorizados de cada documento (tabla document_chunks). Cada
 * fragmento lleva el departamento del documento: es el campo por el que
 * KnowledgeRetrieval filtra en SQL antes de calcular la similitud.
 */
interface ChunkIndex
{
    /**
     * Sustituye todos los fragmentos del documento por estos, de forma
     * atómica: nunca quedan a la vista fragmentos de dos procesamientos
     * distintos. Cada fragmento guarda el departamento del documento y, para
     * las citas, su nombre de archivo y formato.
     *
     * @param non-empty-list<IndexedChunk> $chunks
     */
    public function replaceForDocument(Document $document, array $chunks): void;

    public function deleteForDocument(DocumentId $documentId): void;
}
