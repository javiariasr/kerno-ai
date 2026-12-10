<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine\Type;

use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\GuidType;

/**
 * Columna uuid nativa de PostgreSQL mapeada a un id de dominio concreto.
 *
 * @template T of Uuid
 */
abstract class AbstractUuidType extends GuidType
{
    /**
     * @return class-string<T>
     */
    abstract protected function uuidClass(): string;

    /**
     * @return T|null
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Uuid
    {
        $class = $this->uuidClass();
        if (null === $value || $value instanceof $class) {
            return $value;
        }
        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, $class);
        }

        try {
            return new $class($value);
        } catch (\InvalidArgumentException $e) {
            throw ValueNotConvertible::new($value, $class, null, $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        $class = $this->uuidClass();
        if (null === $value) {
            return null;
        }
        if ($value instanceof $class) {
            return $value->value;
        }

        // Admite el valor en texto (p. ej. en parámetros de DQL), pero
        // validado: un id mal formado no debe llegar a la consulta.
        if (\is_string($value)) {
            try {
                return (new $class($value))->value;
            } catch (\InvalidArgumentException $e) {
                throw InvalidType::new($value, static::class, ['null', 'string', $class], $e);
            }
        }

        throw InvalidType::new($value, static::class, ['null', 'string', $class]);
    }
}
