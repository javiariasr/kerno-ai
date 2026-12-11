<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

enum SuspensionReason: string
{
    /** El propietario está desactivado, ya no es manager o perdió el departamento (D13). */
    case OwnerNotAuthorized = 'owner_not_authorized';
}
