<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

/**
 * - active: se sincroniza según el calendario y bajo demanda.
 * - paused: no se sincroniza; sus documentos se conservan (D26).
 * - suspended: el propietario perdió el acceso (D13); solo sale de este
 *   estado cuando otro manager del departamento la asume.
 */
enum MappingStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case Suspended = 'suspended';
}
