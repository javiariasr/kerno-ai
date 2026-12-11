<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileNotFound;
use App\DocumentIngestion\Domain\Source\Exception\RemoteFileTooLarge;
use App\DocumentIngestion\Domain\Source\RemoteDocumentSource;
use App\DocumentIngestion\Domain\Source\RemoteFile;
use App\DocumentIngestion\Domain\Source\RemoteFolder;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleDriveDocumentSource;

/**
 * Proveedor remoto en memoria con el contrato del puerto: carpetas, archivos
 * con su contenido y fallos programables (credenciales rechazadas, corte del
 * listado tras N archivos, error en la descarga de un archivo concreto).
 */
final class InMemoryRemoteDocumentSource implements RemoteDocumentSource
{
    /** @var array<string, RemoteFolder> */
    private array $folders = [];

    /** @var array<string, array<string, array{file: RemoteFile, content: string}>> por carpeta y archivo */
    private array $files = [];

    /** @var array<string, \Throwable> por id de archivo */
    private array $downloadFailures = [];

    private ?\Throwable $verifyFailure = null;
    private ?\Throwable $listingFailure = null;
    private int $listingFailsAfter = 0;

    /** @var list<string> ids de los archivos descargados, en orden */
    public array $downloads = [];

    public function reset(): void
    {
        $this->folders = $this->files = $this->downloadFailures = $this->downloads = [];
        $this->verifyFailure = $this->listingFailure = null;
        $this->listingFailsAfter = 0;
    }

    public function addFolder(string $id, string $name, ?string $driveId = null): void
    {
        $this->folders[$id] = new RemoteFolder(new RemoteId($id), $name, null === $driveId ? null : new RemoteId($driveId));
        $this->files[$id] ??= [];
    }

    public function putFile(string $folderId, RemoteFile $file, string $content): void
    {
        $this->removeFile($file->id->value);
        $this->files[$folderId][$file->id->value] = ['file' => $file, 'content' => $content];
    }

    public function removeFile(string $fileId): void
    {
        foreach ($this->files as $folderId => $files) {
            unset($this->files[$folderId][$fileId]);
        }
    }

    public function rejectCredentials(?\Throwable $failure): void
    {
        $this->verifyFailure = $failure;
    }

    /**
     * El listado devuelve $after archivos y después lanza $failure; null
     * lo deja de nuevo completo.
     */
    public function failListing(?\Throwable $failure, int $after = 0): void
    {
        $this->listingFailure = $failure;
        $this->listingFailsAfter = $after;
    }

    public function failDownload(string $fileId, ?\Throwable $failure): void
    {
        if (null === $failure) {
            unset($this->downloadFailures[$fileId]);

            return;
        }
        $this->downloadFailures[$fileId] = $failure;
    }

    public function supports(SourceProvider $provider): bool
    {
        return true;
    }

    public function verifyConnection(SourceConnection $connection): void
    {
        if (null !== $this->verifyFailure) {
            throw $this->verifyFailure;
        }
    }

    public function describeFolder(SourceConnection $connection, RemoteId $folderId): RemoteFolder
    {
        $this->verifyConnection($connection);

        return $this->folders[$folderId->value] ?? throw RemoteAccessDenied::because(\sprintf('La carpeta %s no existe o no está compartida.', $folderId));
    }

    /**
     * Las subcarpetas se simulan con el prefijo "id/": todas las carpetas
     * cuyo id empieza por el de la raíz son descendientes.
     */
    public function listFilesRecursively(SourceConnection $connection, RemoteId $folderId): iterable
    {
        $this->describeFolder($connection, $folderId);

        $yielded = 0;
        foreach ($this->files as $id => $files) {
            if ($id !== $folderId->value && !str_starts_with($id, $folderId->value.'/')) {
                continue;
            }
            foreach ($files as ['file' => $file]) {
                if (null !== $this->listingFailure && $yielded >= $this->listingFailsAfter) {
                    throw $this->listingFailure;
                }
                ++$yielded;

                yield $file;
            }
        }
        if (null !== $this->listingFailure) {
            throw $this->listingFailure;
        }
    }

    public function download(SourceConnection $connection, RemoteFile $file, string $targetPath, int $maxBytes): void
    {
        $this->downloads[] = $file->id->value;
        if (isset($this->downloadFailures[$file->id->value])) {
            throw $this->downloadFailures[$file->id->value];
        }

        foreach ($this->files as $files) {
            if (isset($files[$file->id->value])) {
                $content = $files[$file->id->value]['content'];
                // Como el adaptador real: una exportación de Google se corta a 10 MB.
                if ($file->isExport()) {
                    $maxBytes = min($maxBytes, GoogleDriveDocumentSource::EXPORT_MAX_BYTES);
                }
                if (\strlen($content) > $maxBytes) {
                    throw $file->isExport() ? RemoteFileTooLarge::export($file->id, 'demasiado grande') : RemoteFileTooLarge::download($file->id, $maxBytes);
                }
                file_put_contents($targetPath, $content);

                return;
            }
        }

        throw RemoteFileNotFound::withId($file->id);
    }
}
