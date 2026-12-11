<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileNotFound;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileTooLarge;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;

/**
 * Puerto hacia un proveedor de almacenamiento remoto. Recibe la conexión con
 * las credenciales cifradas: solo el adaptador las descifra, así que el
 * secreto en claro no sale de Infrastructure (D14).
 */
interface RemoteDocumentSource
{
    public function supports(SourceProvider $provider): bool;

    /**
     * Comprueba que las credenciales son válidas.
     *
     * @throws RemoteAccessDenied
     * @throws RemoteSourceUnavailable
     */
    public function verifyConnection(SourceConnection $connection): void;

    /**
     * @throws RemoteAccessDenied      si la carpeta no existe, no es una carpeta o la cuenta no tiene acceso
     * @throws RemoteSourceUnavailable
     */
    public function describeFolder(SourceConnection $connection, RemoteId $folderId): RemoteFolder;

    /**
     * Todos los archivos (no carpetas) bajo la carpeta, en cualquier nivel,
     * excluidos los de la papelera. Si el listado no puede completarse lanza
     * una excepción, aunque ya haya devuelto archivos: quien lo consume solo
     * puede deducir borrados de un listado terminado (D19).
     *
     * @return iterable<RemoteFile>
     *
     * @throws RemoteAccessDenied
     * @throws RemoteSourceUnavailable
     */
    public function listFilesRecursively(SourceConnection $connection, RemoteId $folderId): iterable;

    /**
     * Descarga (o exporta, si es un formato nativo) el archivo en targetPath
     * sin cargarlo entero en memoria.
     *
     * @throws RemoteFileTooLarge
     * @throws RemoteFileNotFound
     * @throws RemoteAccessDenied
     * @throws RemoteSourceUnavailable
     */
    public function download(SourceConnection $connection, RemoteFile $file, string $targetPath, int $maxBytes): void;
}
