<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\DocumentIngestion\Domain\Storage\Exception\InvalidStorageKey;
use App\DocumentIngestion\Domain\Storage\Exception\StoredFileNotFound;
use App\DocumentIngestion\Domain\Storage\StorageKey;

final class InMemoryDocumentStorage implements DocumentStorage
{
    /** @var array<string, string> */
    private array $files = [];

    public function store(StorageKey $key, string $sourcePath): void
    {
        $contents = file_get_contents($sourcePath);
        \assert(\is_string($contents));
        $this->files[$key->value] = $contents;
    }

    public function put(StorageKey $key, string $contents): void
    {
        $this->files[$key->value] = $contents;
    }

    public function open(StorageKey $key): mixed
    {
        if (!isset($this->files[$key->value])) {
            throw StoredFileNotFound::forKey($key);
        }

        $handle = fopen('php://memory', 'w+');
        \assert(\is_resource($handle));
        fwrite($handle, $this->files[$key->value]);
        rewind($handle);

        return $handle;
    }

    public function putArtifact(StorageKey $key, string $contents): void
    {
        if ($key->isOriginal()) {
            throw InvalidStorageKey::notAnArtifact($key);
        }
        $this->files[$key->value] = $contents;
    }

    public function getArtifact(StorageKey $key): ?string
    {
        return $this->files[$key->value] ?? null;
    }

    public function exists(StorageKey $key): bool
    {
        return isset($this->files[$key->value]);
    }

    public function deleteDocument(OwningDepartmentId $departmentId, DocumentId $documentId): void
    {
        $prefix = $departmentId->value.'/'.$documentId->value.'/';
        foreach (array_keys($this->files) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->files[$key]);
            }
        }
    }
}
