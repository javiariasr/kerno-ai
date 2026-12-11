<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Document\ContentHash;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<ContentHash>
 */
final class ContentHashType extends AbstractStringValueType
{
    protected function valueClass(): string
    {
        return ContentHash::class;
    }

    protected function fromString(string $value): ContentHash
    {
        return new ContentHash($value);
    }

    protected function toString(object $value): string
    {
        return $value->value;
    }
}
