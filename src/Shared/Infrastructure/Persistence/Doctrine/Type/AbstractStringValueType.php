<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Columna varchar mapeada a un Value Object de un único string. La
 * validación la hace el constructor del Value Object.
 *
 * @template T of object
 */
abstract class AbstractStringValueType extends StringType
{
    /**
     * @return class-string<T>
     */
    abstract protected function valueClass(): string;

    /**
     * @return T
     */
    abstract protected function fromString(string $value): object;

    /**
     * @param T $value
     */
    abstract protected function toString(object $value): string;

    /**
     * @return T|null
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?object
    {
        $class = $this->valueClass();
        if (null === $value || $value instanceof $class) {
            return $value;
        }
        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, $class);
        }

        try {
            return $this->fromString($value);
        } catch (\InvalidArgumentException $e) {
            throw ValueNotConvertible::new($value, $class, null, $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        $class = $this->valueClass();
        if (null === $value) {
            return null;
        }
        if ($value instanceof $class) {
            return $this->toString($value);
        }
        if (\is_string($value)) {
            try {
                return $this->toString($this->fromString($value));
            } catch (\InvalidArgumentException $e) {
                throw InvalidType::new($value, static::class, ['null', 'string', $class], $e);
            }
        }

        throw InvalidType::new($value, static::class, ['null', 'string', $class]);
    }
}
