<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Source\RemoteId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<RemoteId>
 */
final class RemoteIdType extends AbstractStringValueType
{
    protected function valueClass(): string
    {
        return RemoteId::class;
    }

    protected function fromString(string $value): RemoteId
    {
        return new RemoteId($value);
    }

    protected function toString(object $value): string
    {
        return $value->value;
    }
}
