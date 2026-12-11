<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

use App\Shared\Domain\ValueObject\Uuid;

/**
 * Usuario que subió el documento (id de un usuario de IdentityAccess). El
 * worker reconstruye con él el SecurityContext antes de procesarlo.
 */
final readonly class UploaderId extends Uuid
{
}
