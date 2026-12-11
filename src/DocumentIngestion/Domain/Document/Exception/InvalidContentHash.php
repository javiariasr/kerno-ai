<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

final class InvalidContentHash extends \InvalidArgumentException
{
    public static function fromValue(string $value): self
    {
        return new self(\sprintf('"%s" no es un SHA-256 en hexadecimal (64 caracteres).', $value));
    }
}
