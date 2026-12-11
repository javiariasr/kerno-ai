<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Storage;

final class LocalStorageFailure extends \RuntimeException
{
    public static function outsideDepartment(string $path): self
    {
        return new self(\sprintf('La ruta %s sale del directorio de su departamento (enlace simbólico o ruta manipulada).', $path));
    }

    public static function unreadableSource(string $path): self
    {
        return new self(\sprintf('No se puede leer el archivo de origen %s.', $path));
    }

    public static function io(string $operation, string $path): self
    {
        $error = error_get_last()['message'] ?? 'error desconocido';

        return new self(\sprintf('No se pudo %s %s: %s', $operation, $path, $error));
    }
}
