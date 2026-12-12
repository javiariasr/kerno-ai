<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Persistence\Dbal;

use App\KnowledgeRetrieval\Domain\Conversation\ChunkCitationReader;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use App\KnowledgeRetrieval\Domain\Search\SourceDocumentId;
use App\Shared\Infrastructure\Persistence\Dbal\DbalRow;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Un documento sigue disponible mientras tenga fragmentos en
 * searchable_chunks, la vista pública de DocumentIngestion (D29): no incluye
 * los borrados y conserva los que se están reprocesando.
 */
final readonly class DbalChunkCitationReader implements ChunkCitationReader
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function stillAvailable(array $documentIds, array $authorizedDepartments): array
    {
        if ([] === $documentIds || [] === $authorizedDepartments) {
            return [];
        }

        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT document_id FROM searchable_chunks WHERE document_id IN (:documents) AND department_id IN (:departments)',
            [
                'documents' => array_map(static fn (SourceDocumentId $id): string => $id->value, $documentIds),
                'departments' => array_map(static fn (SourceDepartmentId $id): string => $id->value, $authorizedDepartments),
            ],
            ['documents' => ArrayParameterType::STRING, 'departments' => ArrayParameterType::STRING],
        );

        return array_map(static fn (mixed $id): SourceDocumentId => new SourceDocumentId(DbalRow::string($id)), $ids);
    }
}
