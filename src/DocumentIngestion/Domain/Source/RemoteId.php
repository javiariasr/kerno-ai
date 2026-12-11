<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;

/**
 * Identificador de un archivo, carpeta o unidad en el proveedor remoto. Se
 * trata como opaco: solo se exige ASCII imprimible sin espacios, que cubre
 * los ids de Drive y de Microsoft Graph.
 */
final readonly class RemoteId implements \Stringable
{
    public const int MAX_LENGTH = 255;
    private const string PATTERN = '/^[\x21-\x7E]{1,255}$/D';

    public string $value;

    public function __construct(string $value)
    {
        if (1 !== preg_match(self::PATTERN, $value)) {
            throw InvalidRemoteReference::invalidId($value);
        }

        $this->value = $value;
    }

    public function equals(self $other): bool
    {
        return $other->value === $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
