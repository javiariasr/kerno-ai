<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\Exception\DocumentNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetDocumentHandler
{
    public function __construct(
        private DocumentReadModel $documents,
    ) {
    }

    /**
     * @throws DocumentNotFound si no existe, está borrado o es de un departamento ajeno (D10)
     */
    public function __invoke(GetDocument $query): DocumentView
    {
        $id = new DocumentId($query->documentId);

        return $this->documents->byId($query->actor, $id->value) ?? throw DocumentNotFound::withId($id);
    }
}
