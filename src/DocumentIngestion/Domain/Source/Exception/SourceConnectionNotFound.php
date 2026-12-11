<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\SourceConnectionId;

final class SourceConnectionNotFound extends \DomainException
{
    public static function withId(SourceConnectionId $id): self
    {
        return new self(\sprintf('No existe la conexión %s.', $id));
    }
}
