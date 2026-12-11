<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<StorageKey>
 */
final class StorageKeyType extends AbstractStringValueType
{
    protected function valueClass(): string
    {
        return StorageKey::class;
    }

    protected function fromString(string $value): StorageKey
    {
        return new StorageKey($value);
    }

    protected function toString(object $value): string
    {
        return $value->value;
    }
}
