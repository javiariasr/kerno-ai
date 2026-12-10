<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\User\Exception\InvalidHashedPassword;

/**
 * Hash ya calculado por el adaptador de PasswordHasher. El dominio no conoce
 * el algoritmo; solo garantiza que el valor no está vacío y cabe en la columna.
 */
final readonly class HashedPassword
{
    private const int MAX_LENGTH = 255;

    public function __construct(
        #[\SensitiveParameter]
        public string $value,
    ) {
        if ('' === $value || \strlen($value) > self::MAX_LENGTH) {
            throw InvalidHashedPassword::create(self::MAX_LENGTH);
        }
    }

    /**
     * @return array{value: string}
     */
    public function __debugInfo(): array
    {
        return ['value' => '***'];
    }
}
