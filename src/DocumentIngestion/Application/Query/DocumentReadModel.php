<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query;

use App\IdentityAccess\Application\Security\SecurityContext;

/**
 * Lecturas de documentos para la interfaz, siempre acotadas a los
 * departamentos autorizados del SecurityContext. El filtro se aplica en SQL;
 * ROLE_ADMIN no lo amplía. Los documentos borrados no se devuelven.
 */
interface DocumentReadModel
{
    /**
     * Ordenados del más reciente al más antiguo.
     */
    public function list(SecurityContext $context, DocumentListCriteria $criteria): DocumentPage;

    /**
     * null si no existe, está borrado o pertenece a un departamento no
     * autorizado: quien llama no puede distinguir estos casos (D10, 404).
     */
    public function byId(SecurityContext $context, string $documentId): ?DocumentView;
}
