<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Source\RemoteFingerprint;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<RemoteFingerprint>
 */
final class RemoteFingerprintType extends AbstractStringValueType
{
    protected function valueClass(): string
    {
        return RemoteFingerprint::class;
    }

    protected function fromString(string $value): RemoteFingerprint
    {
        return RemoteFingerprint::fromString($value);
    }

    protected function toString(object $value): string
    {
        return $value->value;
    }
}
