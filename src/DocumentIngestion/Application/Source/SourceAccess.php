<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Command\DocumentAccess;
use App\DocumentIngestion\Domain\Source\Exception\FolderMappingNotFound;
use App\DocumentIngestion\Domain\Source\Exception\InactiveSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionNotFound;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMappingRepository;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceConnectionRepository;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextProvider;

/**
 * Reglas de acceso de los orígenes remotos (D25):
 *
 * - Las conexiones (credenciales) solo las gestiona ROLE_ADMIN.
 * - Las vinculaciones las gestiona un ROLE_MANAGER de su departamento; una
 *   de otro departamento se trata como inexistente.
 * - El propietario de una vinculación (D13) debe seguir activo, con
 *   ROLE_MANAGER y en el departamento para que se sincronice en su nombre.
 */
final readonly class SourceAccess
{
    public function __construct(
        private SourceConnectionRepository $connections,
        private FolderDepartmentMappingRepository $mappings,
        private SecurityContextProvider $securityContexts,
    ) {
    }

    public static function assertAdmin(SecurityContext $actor): void
    {
        $actor->isAdmin() || throw AccessDenied::adminRequired($actor);
    }

    /**
     * @throws SourceConnectionNotFound
     * @throws InactiveSourceConnection si se pide activa y no lo está
     */
    public function connection(SourceConnectionId $id, bool $mustBeActive = true): SourceConnection
    {
        $connection = $this->connections->ofId($id) ?? throw SourceConnectionNotFound::withId($id);
        if ($mustBeActive && !$connection->isActive()) {
            throw InactiveSourceConnection::withId($id);
        }

        return $connection;
    }

    /**
     * @throws AccessDenied          sin ROLE_MANAGER
     * @throws FolderMappingNotFound si no existe o es de otro departamento
     */
    public function manageableMapping(SecurityContext $actor, string $mappingId): FolderDepartmentMapping
    {
        $actor->hasRole(DocumentAccess::MANAGER_ROLE) || throw AccessDenied::roleRequired($actor, DocumentAccess::MANAGER_ROLE);

        $id = new FolderMappingId($mappingId);
        $mapping = $this->mappings->ofId($id);
        if (null === $mapping || !$actor->hasDepartment($mapping->departmentId()->value)) {
            throw FolderMappingNotFound::withId($id);
        }

        return $mapping;
    }

    /**
     * Contexto del propietario con sus departamentos actuales, o null si ya
     * no puede gestionar el departamento de la vinculación.
     */
    public function authorizedOwner(FolderDepartmentMapping $mapping): ?SecurityContext
    {
        try {
            $owner = $this->securityContexts->forUser($mapping->ownerId()->value);
        } catch (NotAuthenticated) {
            return null;
        }

        return $owner->hasRole(DocumentAccess::MANAGER_ROLE) && $owner->hasDepartment($mapping->departmentId()->value) ? $owner : null;
    }
}
