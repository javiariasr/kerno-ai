<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Storage;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\DocumentIngestion\Domain\Storage\Exception\InvalidStorageKey;
use App\DocumentIngestion\Domain\Storage\Exception\StoredFileNotFound;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Archivos de los documentos en disco, bajo DOCUMENT_STORAGE_DIR:
 * {departamento}/{documento}/original.{ext} y sus archivos derivados.
 *
 * StorageKey ya impide "..", rutas absolutas y nombres libres. Además, antes
 * de cada operación se comprueba que la ruta canónica (con los enlaces
 * simbólicos resueltos) del directorio del documento queda dentro del
 * directorio de su departamento, y este dentro de la raíz: un enlace
 * simbólico plantado en el disco no puede llevar a otro departamento.
 *
 * Las escrituras van a un temporal en el mismo directorio y se renombran:
 * nadie lee nunca un archivo a medio escribir.
 */
final readonly class LocalDocumentStorage implements DocumentStorage
{
    private const int DIRECTORY_MODE = 0750;
    private const int FILE_MODE = 0640;

    private string $root;
    private Filesystem $filesystem;

    public function __construct(
        #[Autowire(env: 'DOCUMENT_STORAGE_DIR')]
        string $storageDir,
        #[Autowire(param: 'kernel.project_dir')]
        string $projectDir,
    ) {
        $this->root = Path::canonicalize(Path::makeAbsolute($storageDir, $projectDir));
        $this->filesystem = new Filesystem();
    }

    public function store(StorageKey $key, string $sourcePath): void
    {
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw LocalStorageFailure::unreadableSource($sourcePath);
        }

        $this->write($key, static function (string $temporary) use ($sourcePath): bool {
            return copy($sourcePath, $temporary);
        });
    }

    public function open(StorageKey $key): mixed
    {
        $path = $this->pathFor($key, false);
        if (!is_file($path)) {
            throw StoredFileNotFound::forKey($key);
        }

        $handle = @fopen($path, 'r');
        if (false === $handle) {
            throw LocalStorageFailure::io('abrir', $path);
        }

        return $handle;
    }

    public function putArtifact(StorageKey $key, string $contents): void
    {
        if ($key->isOriginal()) {
            throw InvalidStorageKey::notAnArtifact($key);
        }

        $this->write($key, static function (string $temporary) use ($contents): bool {
            return false !== file_put_contents($temporary, $contents);
        });
    }

    public function getArtifact(StorageKey $key): ?string
    {
        $path = $this->pathFor($key, false);
        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if (false === $contents) {
            throw LocalStorageFailure::io('leer', $path);
        }

        return $contents;
    }

    public function exists(StorageKey $key): bool
    {
        return is_file($this->pathFor($key, false));
    }

    public function deleteDocument(OwningDepartmentId $departmentId, DocumentId $documentId): void
    {
        $directory = $this->documentDirectory($departmentId, $documentId, false);
        if (is_dir($directory) || is_link($directory)) {
            // remove() no sigue enlaces simbólicos: como mucho borra el enlace.
            $this->filesystem->remove($directory);
        }
    }

    /**
     * @param callable(string): bool $writer escribe el contenido en la ruta temporal recibida
     */
    private function write(StorageKey $key, callable $writer): void
    {
        $target = $this->pathFor($key, true);
        $temporary = \dirname($target).'/.tmp-'.bin2hex(random_bytes(8));

        try {
            if (!@$writer($temporary)) {
                throw LocalStorageFailure::io('escribir', $temporary);
            }
            if (!@chmod($temporary, self::FILE_MODE)) {
                throw LocalStorageFailure::io('cambiar los permisos de', $temporary);
            }
            // rename() sustituye la entrada de directorio: si el destino fuera
            // un enlace simbólico, se reemplaza el enlace, no su objetivo.
            if (!@rename($temporary, $target)) {
                throw LocalStorageFailure::io('mover', $temporary);
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function pathFor(StorageKey $key, bool $create): string
    {
        $path = $this->documentDirectory($key->departmentId(), $key->documentId(), $create).'/'.$key->fileName();
        // Leer un archivo que es un enlace simbólico seguiría el enlace.
        if (is_link($path)) {
            throw LocalStorageFailure::outsideDepartment($path);
        }

        return $path;
    }

    private function documentDirectory(OwningDepartmentId $departmentId, DocumentId $documentId, bool $create): string
    {
        $departmentDirectory = $this->root.'/'.$departmentId->value;
        $documentDirectory = $departmentDirectory.'/'.$documentId->value;

        if ($create) {
            // La raíz puede no existir en un entorno limpio, ni tampoco sus
            // padres (var/storage). Los directorios de departamento y de
            // documento cuelgan siempre de uno ya creado.
            $this->ensureDirectory($this->root, recursive: true);
            $this->ensureDirectory($departmentDirectory);
            $this->ensureDirectory($documentDirectory);
        }

        if (file_exists($documentDirectory) || is_link($documentDirectory)) {
            $this->assertInsideDepartment($departmentDirectory, $documentDirectory);
        }

        return $documentDirectory;
    }

    private function ensureDirectory(string $directory, bool $recursive = false): void
    {
        if (is_dir($directory)) {
            return;
        }
        // !is_dir(): otro proceso (la web o el worker) pudo crearlo a la vez.
        if (!@mkdir($directory, self::DIRECTORY_MODE, $recursive) && !is_dir($directory)) {
            throw LocalStorageFailure::io('crear el directorio', $directory);
        }
        // mkdir() aplica la umask del proceso: se fijan los permisos exactos.
        @chmod($directory, self::DIRECTORY_MODE);
    }

    private function assertInsideDepartment(string $departmentDirectory, string $documentDirectory): void
    {
        $root = realpath($this->root);
        $department = realpath($departmentDirectory);
        $document = realpath($documentDirectory);

        if (false === $root || false === $department || false === $document
            || $department !== $root.'/'.basename($departmentDirectory)
            || $document !== $department.'/'.basename($documentDirectory)) {
            throw LocalStorageFailure::outsideDepartment($documentDirectory);
        }
    }
}
