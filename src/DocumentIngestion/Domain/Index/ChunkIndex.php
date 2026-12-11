<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Index;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;

/**
 * Fragmentos vectorizados de cada documento (tabla document_chunks). Cada
 * fragmento lleva el departamento del documento: es el campo por el que
 * KnowledgeRetrieval filtra en SQL antes de calcular la similitud.
 */
interface ChunkIndex
{
    /**
     * Sustituye todos los fragmentos del documento por estos. Se llama dentro
     * de la transacción que marca el documento como indexado, para que nunca
     * queden a la vista fragmentos de dos procesamientos distintos.
     *
     * @param non-empty-list<IndexedChunk> $chunks
     */
    public function replaceForDocument(DocumentId $documentId, OwningDepartmentId $departmentId, array $chunks): void;

    public function deleteForDocument(DocumentId $documentId): void;
}
