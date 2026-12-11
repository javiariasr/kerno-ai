<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;

final class InvalidRemoteReference extends \InvalidArgumentException
{
    public static function invalidId(string $value): self
    {
        return new self(\sprintf('"%s" no es un identificador remoto válido.', $value));
    }

    public static function invalidFingerprint(string $value): self
    {
        return new self(\sprintf('"%s" no es una huella de archivo remoto válida.', $value));
    }

    public static function invalidMimeType(string $value): self
    {
        return new self(\sprintf('"%s" no es un tipo MIME válido.', $value));
    }

    public static function invalidSize(int $size): self
    {
        return new self(\sprintf('El tamaño de un archivo remoto no puede ser negativo (%d).', $size));
    }

    public static function invalidFolderName(string $name): self
    {
        return new self(\sprintf('"%s" no es un nombre de carpeta válido.', $name));
    }

    public static function shortcutCannotBeExported(RemoteId $id): self
    {
        return new self(\sprintf('El acceso directo %s no puede tener formato de exportación.', $id));
    }

    public static function notASkipStatus(TrackedFileStatus $status): self
    {
        return new self(\sprintf('"%s" no es un estado de archivo omitido.', $status->value));
    }

    public static function externalIdMismatch(RemoteId $expected, RemoteId $actual): self
    {
        return new self(\sprintf('Se esperaba el archivo remoto %s y se recibió %s.', $expected, $actual));
    }

    public static function folderMismatch(RemoteId $expected, RemoteId $actual): self
    {
        return new self(\sprintf('Se esperaba la carpeta remota %s y se recibió %s.', $expected, $actual));
    }
}
