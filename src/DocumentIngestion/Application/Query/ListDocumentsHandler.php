<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Cualquier rol ve los documentos de sus departamentos; el read model
 * filtra en SQL por los departamentos del SecurityContext.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListDocumentsHandler
{
    public function __construct(
        private DocumentReadModel $documents,
    ) {
    }

    public function __invoke(ListDocuments $query): DocumentPage
    {
        return $this->documents->list($query->actor, $query->criteria);
    }
}
