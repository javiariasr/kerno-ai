<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Documento importado que se borra por un cambio en el origen o en la
 * vinculación. reason:
 *
 * - deleted_at_source: el archivo ya no está bajo la carpeta (D19);
 * - unlinked: se desvinculó la carpeta (D26);
 * - no_longer_importable: ahora se omite (formato, tamaño) o es duplicado;
 * - format_changed: el archivo cambió de formato y se importa como otro.
 *
 * actor es quien desvincula o el propietario de la vinculación; null si ya
 * no está autorizado.
 */
final readonly class RemoteDocumentRemoved implements Event
{
    public const string DELETED_AT_SOURCE = 'deleted_at_source';
    public const string UNLINKED = 'unlinked';
    public const string NO_LONGER_IMPORTABLE = 'no_longer_importable';
    public const string FORMAT_CHANGED = 'format_changed';

    public function __construct(
        public ?SecurityContext $actor,
        public string $documentId,
        public string $departmentId,
        public string $mappingId,
        public string $externalId,
        public string $fileName,
        public string $previousStatus,
        public int $deletedChunkCount,
        public string $reason,
        public ?string $trigger,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
