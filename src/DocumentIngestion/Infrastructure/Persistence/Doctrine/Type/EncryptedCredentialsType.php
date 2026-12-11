<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Source\EncryptedCredentials;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<EncryptedCredentials>
 */
final class EncryptedCredentialsType extends AbstractStringValueType
{
    protected function valueClass(): string
    {
        return EncryptedCredentials::class;
    }

    protected function fromString(string $value): EncryptedCredentials
    {
        return new EncryptedCredentials($value);
    }

    protected function toString(object $value): string
    {
        return $value->value;
    }
}
