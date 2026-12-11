<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

final class InvalidFileName extends \InvalidArgumentException
{
    public static function empty(string $value): self
    {
        return new self(\sprintf('"%s" no contiene un nombre de archivo.', $value));
    }

    public static function notUtf8(): self
    {
        return new self('El nombre de archivo no está codificado en UTF-8.');
    }
}
