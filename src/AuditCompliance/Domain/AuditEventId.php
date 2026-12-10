<?php

declare(strict_types=1);

namespace App\AuditCompliance\Domain;

use App\Shared\Domain\ValueObject\Uuid;

final readonly class AuditEventId extends Uuid
{
}
