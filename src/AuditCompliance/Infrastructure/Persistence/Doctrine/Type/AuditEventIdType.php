<?php

declare(strict_types=1);

namespace App\AuditCompliance\Infrastructure\Persistence\Doctrine\Type;

use App\AuditCompliance\Domain\AuditEventId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<AuditEventId>
 */
final class AuditEventIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return AuditEventId::class;
    }
}
