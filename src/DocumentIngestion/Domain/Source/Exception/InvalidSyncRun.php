<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\SyncTrigger;

final class InvalidSyncRun extends \InvalidArgumentException
{
    public static function negativeCounter(string $counter, int $value): self
    {
        return new self(\sprintf('El contador %s no puede ser negativo (%d).', $counter, $value));
    }

    public static function requesterRequired(SyncTrigger $trigger): self
    {
        return new self(\sprintf('Una sincronización "%s" necesita el usuario que la pide.', $trigger->value));
    }

    public static function requesterNotAllowed(SyncTrigger $trigger): self
    {
        return new self(\sprintf('Una sincronización "%s" actúa como el propietario y no lleva solicitante.', $trigger->value));
    }

    public static function emptyError(): self
    {
        return new self('Una sincronización fallida necesita el error.');
    }

    public static function invalidTimeout(int $seconds): self
    {
        return new self(\sprintf('El tiempo máximo de una sincronización debe ser positivo (%d).', $seconds));
    }
}
