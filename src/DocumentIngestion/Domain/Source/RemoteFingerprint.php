<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;

/**
 * Huella del contenido de un archivo remoto según el proveedor, sin
 * descargarlo (D16): un checksum para los archivos binarios o el número de
 * revisión para los formatos nativos, que no tienen checksum. Si no cambia,
 * el archivo no se vuelve a descargar.
 */
final readonly class RemoteFingerprint implements \Stringable
{
    private const string PATTERN = '/^(sha256:[0-9a-f]{64}|md5:[0-9a-f]{32}|revision:[\x21-\x7E]{1,100})$/D';

    public string $value;

    private function __construct(string $value)
    {
        if (1 !== preg_match(self::PATTERN, $value)) {
            throw InvalidRemoteReference::invalidFingerprint($value);
        }

        $this->value = $value;
    }

    public static function sha256(string $hex): self
    {
        return new self('sha256:'.strtolower($hex));
    }

    public static function md5(string $hex): self
    {
        return new self('md5:'.strtolower($hex));
    }

    public static function revision(string $revision): self
    {
        return new self('revision:'.$revision);
    }

    /**
     * Valor ya guardado, con su prefijo.
     */
    public static function fromString(string $value): self
    {
        return new self($value);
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
