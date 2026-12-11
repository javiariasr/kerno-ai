<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\InvalidEncryptedCredentials;

/**
 * Credenciales de una conexión ya cifradas (D14): "v{versión de la
 * clave}:{base64}". El dominio no las descifra ni conoce su formato en claro;
 * solo el adaptador del proveedor lo hace. No implementa Stringable para que
 * no acaben en un mensaje o un log por descuido.
 */
final readonly class EncryptedCredentials
{
    private const string PATTERN = '/^v([1-9][0-9]{0,2}):[A-Za-z0-9+\/]+={0,2}$/D';

    public string $value;

    public function __construct(string $value)
    {
        if (1 !== preg_match(self::PATTERN, $value)) {
            throw InvalidEncryptedCredentials::malformed();
        }

        $this->value = $value;
    }

    /**
     * Versión de la clave con la que se cifraron, para poder rotarla.
     */
    public function keyVersion(): int
    {
        return (int) substr($this->value, 1, (int) strpos($this->value, ':') - 1);
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->value, $other->value);
    }
}
