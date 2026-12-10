<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Persistence\Doctrine\Type;

use App\IdentityAccess\Domain\User\Email;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<Email>
 */
final class EmailType extends AbstractStringValueType
{
    protected function valueClass(): string
    {
        return Email::class;
    }

    protected function fromString(string $value): Email
    {
        return new Email($value);
    }

    protected function toString(object $value): string
    {
        return $value->value;
    }
}
