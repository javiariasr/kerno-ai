<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User\Exception;

final class InvalidEmail extends \InvalidArgumentException
{
    public static function fromValue(string $value): self
    {
        return new self(\sprintf('"%s" no es un email válido.', $value));
    }
}
