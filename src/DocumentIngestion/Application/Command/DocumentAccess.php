<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Command;

use App\DocumentIngestion\Domain\Document\Document;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentRepository;
use App\DocumentIngestion\Domain\Document\Exception\DocumentNotFound;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\SecurityContext;

/**
 * Reglas de gestión de documentos (D10): subir, borrar y reprocesar exigen
 * ROLE_MANAGER (ROLE_ADMIN lo incluye) y pertenecer al departamento del
 * documento. ROLE_ADMIN no tiene acceso a departamentos que no son suyos.
 */
final readonly class DocumentAccess
{
    public const string MANAGER_ROLE = 'ROLE_MANAGER';

    public function __construct(
        private DocumentRepository $documents,
    ) {
    }

    public static function assertCanManageDepartment(SecurityContext $actor, string $departmentId): void
    {
        $actor->hasRole(self::MANAGER_ROLE) || throw AccessDenied::roleRequired($actor, self::MANAGER_ROLE);
        $actor->hasDepartment($departmentId) || throw AccessDenied::departmentNotAuthorized($actor, $departmentId);
    }

    /**
     * Un documento de otro departamento se trata como inexistente: quien
     * llama no puede saber que existe (404).
     *
     * @throws AccessDenied     sin ROLE_MANAGER
     * @throws DocumentNotFound si no existe o es de un departamento ajeno
     */
    public function manageableDocument(SecurityContext $actor, string $documentId): Document
    {
        $actor->hasRole(self::MANAGER_ROLE) || throw AccessDenied::roleRequired($actor, self::MANAGER_ROLE);

        $id = new DocumentId($documentId);
        $document = $this->documents->ofId($id);
        if (null === $document || !$actor->hasDepartment($document->departmentId()->value)) {
            throw DocumentNotFound::withId($id);
        }

        return $document;
    }
}
