<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Persistence\Doctrine\Type;

use App\IdentityAccess\Domain\User\HashedPassword;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<HashedPassword>
 */
final class HashedPasswordType extends AbstractStringValueType
{
    protected function valueClass(): string
    {
        return HashedPassword::class;
    }

    protected function fromString(string $value): HashedPassword
    {
        return new HashedPassword($value);
    }

    protected function toString(object $value): string
    {
        return $value->value;
    }
}
