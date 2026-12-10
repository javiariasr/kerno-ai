<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\User\Exception\InvalidEmail;

final readonly class Email implements \Stringable
{
    private const int MAX_LENGTH = 180;

    public string $value;

    public function __construct(string $value)
    {
        // Se guarda en minúsculas para que la unicidad no dependa de cómo
        // escriba el usuario su email al iniciar sesión.
        $normalized = mb_strtolower(trim($value));

        if (mb_strlen($normalized) > self::MAX_LENGTH || false === filter_var($normalized, \FILTER_VALIDATE_EMAIL)) {
            throw InvalidEmail::fromValue($value);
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
