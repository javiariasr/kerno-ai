<?php

declare(strict_types=1);

namespace App\Shared\Domain\Exception;

final class InvalidUuid extends \InvalidArgumentException
{
    public static function fromValue(string $value, string $type): self
    {
        return new self(\sprintf('"%s" no es un UUID válido para %s.', $value, $type));
    }
}
