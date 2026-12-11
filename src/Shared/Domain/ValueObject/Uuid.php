<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

use App\Shared\Domain\Exception\InvalidUuid;

/**
 * Base de los identificadores de agregado. Solo valida y normaliza: generar
 * UUIDs es responsabilidad de Infrastructure, porque Domain no puede depender
 * de librerías externas.
 */
abstract readonly class Uuid implements \Stringable
{
    private const string PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    public string $value;

    final public function __construct(string $value)
    {
        // PostgreSQL devuelve los uuid en minúsculas: normalizar evita que
        // dos representaciones del mismo id se consideren distintas.
        $normalized = strtolower($value);

        if (1 !== preg_match(self::PATTERN, $normalized)) {
            throw InvalidUuid::fromValue($value, static::class);
        }

        $this->value = $normalized;
    }

    /**
     * Dos ids solo son iguales si además son del mismo tipo: un UserId nunca
     * equivale a un DepartmentId con el mismo valor.
     */
    public function equals(self $other): bool
    {
        return $other::class === static::class && $other->value === $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
