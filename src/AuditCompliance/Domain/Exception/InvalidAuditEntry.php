<?php

declare(strict_types=1);

namespace App\AuditCompliance\Domain\Exception;

final class InvalidAuditEntry extends \InvalidArgumentException
{
    public static function invalidActor(string $userId): self
    {
        return new self(\sprintf('"%s" no es un id de usuario válido para la auditoría.', $userId));
    }

    public static function metadataNotSerializable(\JsonException $previous): self
    {
        return new self('Los metadatos de auditoría deben poder serializarse a JSON.', 0, $previous);
    }
}
