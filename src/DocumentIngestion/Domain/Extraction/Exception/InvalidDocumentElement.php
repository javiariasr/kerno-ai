<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Extraction\Exception;

final class InvalidDocumentElement extends \InvalidArgumentException
{
    public static function emptyText(): self
    {
        return new self('Un elemento de texto del documento no puede estar vacío.');
    }

    public static function invalidPage(int $page): self
    {
        return new self(\sprintf('Número de página no válido: %d.', $page));
    }

    public static function invalidHeadingLevel(int $level): self
    {
        return new self(\sprintf('Nivel de encabezado no válido: %d.', $level));
    }

    public static function emptyTable(): self
    {
        return new self('Una tabla debe tener al menos una fila.');
    }

    public static function invalidHeaderRowCount(int $headerRowCount, int $rowCount): self
    {
        return new self(\sprintf('La tabla tiene %d filas y no puede tener %d de cabecera.', $rowCount, $headerRowCount));
    }
}
