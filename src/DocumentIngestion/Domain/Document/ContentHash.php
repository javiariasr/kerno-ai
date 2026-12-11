<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

use App\DocumentIngestion\Domain\Document\Exception\InvalidContentHash;

/**
 * SHA-256 del contenido del archivo en hexadecimal. Junto con el departamento
 * identifica un documento para la deduplicación (decisión D9).
 */
final readonly class ContentHash implements \Stringable
{
    private const string PATTERN = '/^[0-9a-f]{64}$/D';

    public string $value;

    public function __construct(string $value)
    {
        $normalized = strtolower($value);
        if (1 !== preg_match(self::PATTERN, $normalized)) {
            throw InvalidContentHash::fromValue($value);
        }

        $this->value = $normalized;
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
