<?php

declare(strict_types=1);

namespace App\IdentityAccess\Domain\User;

use App\IdentityAccess\Domain\User\Exception\PasswordTooWeak;

/**
 * Contraseña en claro, solo de paso hacia el PasswordHasher. Nunca se persiste
 * y se oculta en volcados y trazas.
 */
final readonly class PlainPassword
{
    public const int MIN_LENGTH = 12;

    // Límite de los hashers de Symfony; más largo permitiría un DoS al hashear.
    public const int MAX_LENGTH = 4096;

    public function __construct(
        #[\SensitiveParameter]
        public string $value,
    ) {
        $length = mb_strlen($value);
        if ($length < self::MIN_LENGTH || \strlen($value) > self::MAX_LENGTH) {
            throw PasswordTooWeak::create(self::MIN_LENGTH, self::MAX_LENGTH);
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
