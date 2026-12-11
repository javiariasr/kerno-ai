<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query\Source;

use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use App\IdentityAccess\Application\Security\SecurityContext;

/**
 * Lecturas de vinculaciones para la interfaz, siempre acotadas en SQL a los
 * departamentos autorizados del SecurityContext (ROLE_ADMIN no lo amplía).
 * Una vinculación de otro departamento se trata como inexistente.
 */
interface FolderMappingReadModel
{
    /**
     * Ordenadas por departamento y nombre de carpeta.
     *
     * @return list<FolderMappingView>
     */
    public function list(SecurityContext $context): array;

    public function byId(SecurityContext $context, string $mappingId): ?FolderMappingView;

    /**
     * Últimas ejecuciones de la vinculación, de la más reciente a la más
     * antigua; vacío si no existe o no está autorizada.
     *
     * @return list<SyncRunView>
     */
    public function runs(SecurityContext $context, string $mappingId, int $limit = 20): array;

    /**
     * Archivos rastreados de la vinculación, por nombre.
     *
     * @param list<TrackedFileStatus> $statuses vacío para todos
     */
    public function trackedFiles(SecurityContext $context, string $mappingId, array $statuses = [], int $page = 1, int $perPage = 50): TrackedFilePage;
}
