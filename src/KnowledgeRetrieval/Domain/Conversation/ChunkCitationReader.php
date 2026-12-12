<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation;

use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use App\KnowledgeRetrieval\Domain\Search\SourceDocumentId;

/**
 * Estado actual de los documentos citados. La cita es una copia y no cambia,
 * pero el extracto de un documento borrado no se muestra (D36).
 */
interface ChunkCitationReader
{
    /**
     * De estos documentos, los que siguen disponibles en los departamentos
     * autorizados. Los que faltan se muestran como «documento eliminado».
     *
     * @param list<SourceDocumentId>   $documentIds
     * @param list<SourceDepartmentId> $authorizedDepartments
     *
     * @return array<string, bool> id del documento => si su último reproceso
     *                             falló y puede haber una versión más reciente
     */
    public function stillAvailable(array $documentIds, array $authorizedDepartments): array;
}
