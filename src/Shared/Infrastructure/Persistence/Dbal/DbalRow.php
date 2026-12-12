<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Dbal;

/**
 * Conversión de valores devueltos por pdo_pgsql a tipos PHP.
 *
 * Compartido por los read models DBAL de todos los módulos.
 */
final class DbalRow
{
    public static function string(mixed $value): string
    {
        if (!\is_string($value) && !\is_int($value)) {
            throw new \UnexpectedValueException(\sprintf('Se esperaba texto y se recibió %s.', get_debug_type($value)));
        }

        return (string) $value;
    }

    public static function int(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException(\sprintf('Se esperaba un número y se recibió %s.', get_debug_type($value)));
        }

        return (int) $value;
    }

    public static function float(mixed $value): float
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException(\sprintf('Se esperaba un número y se recibió %s.', get_debug_type($value)));
        }

        return (float) $value;
    }

    public static function bool(mixed $value): bool
    {
        if (!\is_bool($value)) {
            throw new \UnexpectedValueException(\sprintf('Se esperaba un booleano y se recibió %s.', get_debug_type($value)));
        }

        return $value;
    }

    public static function utc(mixed $value): \DateTimeImmutable
    {
        return (new \DateTimeImmutable(self::string($value)))->setTimezone(new \DateTimeZone('UTC'));
    }

    public static function nullableString(mixed $value): ?string
    {
        return null === $value ? null : self::string($value);
    }

    public static function nullableInt(mixed $value): ?int
    {
        return null === $value ? null : self::int($value);
    }

    public static function nullableFloat(mixed $value): ?float
    {
        return null === $value ? null : self::float($value);
    }

    public static function nullableUtc(mixed $value): ?\DateTimeImmutable
    {
        return null === $value ? null : self::utc($value);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function jsonList(mixed $value): array
    {
        $decoded = json_decode(self::string($value), true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($decoded) || !array_is_list($decoded)) {
            throw new \UnexpectedValueException('Se esperaba una lista JSON.');
        }

        $items = [];
        foreach ($decoded as $item) {
            $items[] = \is_array($item) ? $item : ['value' => $item];
        }

        /** @var list<array<string, mixed>> $items */
        return $items;
    }

    /**
     * Escapa los comodines de LIKE para buscar el texto literal.
     */
    public static function likePattern(string $text): string
    {
        return '%'.addcslashes($text, '%_\\').'%';
    }
}
