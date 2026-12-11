<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

use App\DocumentIngestion\Domain\Document\Exception\InvalidFileName;

/**
 * Nombre original del archivo, solo para mostrarlo y citarlo. Nunca forma
 * parte de una ruta del almacenamiento (StorageKey usa los ids).
 *
 * Se sanea en lugar de rechazarse: se queda solo la parte tras el último
 * separador de ruta (algunos navegadores envían "C:\fakepath\…"), se quitan
 * los caracteres de control, se compactan los espacios y, si pasa de 255
 * caracteres, se recorta conservando la extensión.
 */
final readonly class FileName implements \Stringable
{
    public const int MAX_LENGTH = 255;

    public string $value;

    public function __construct(string $value)
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw InvalidFileName::notUtf8();
        }

        $name = preg_replace('/^.*[\/\\\\]/su', '', $value) ?? '';
        // Primero los espacios (tabuladores y saltos de línea incluidos) y
        // después el resto de caracteres de control, para no pegar palabras.
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';
        $name = trim(preg_replace('/\p{C}+/u', '', $name) ?? '');

        if ('' === $name || '.' === $name || '..' === $name) {
            throw InvalidFileName::empty($value);
        }

        $this->value = self::truncate($name);
    }

    /**
     * Extensión en minúsculas, sin el punto; vacía si no tiene.
     */
    public function extension(): string
    {
        $position = mb_strrpos($this->value, '.');
        if (false === $position || 0 === $position) {
            return '';
        }

        return mb_strtolower(mb_substr($this->value, $position + 1));
    }

    public function __toString(): string
    {
        return $this->value;
    }

    private static function truncate(string $name): string
    {
        if (mb_strlen($name) <= self::MAX_LENGTH) {
            return $name;
        }

        $position = mb_strrpos($name, '.');
        $extension = false === $position || 0 === $position ? '' : mb_substr($name, $position);
        // Una "extensión" muy larga no es una extensión: se recorta todo.
        if (mb_strlen($extension) > 16) {
            $extension = '';
        }

        $base = mb_substr($name, 0, mb_strlen($name) - mb_strlen($extension));

        return rtrim(mb_substr($base, 0, self::MAX_LENGTH - mb_strlen($extension))).$extension;
    }
}
