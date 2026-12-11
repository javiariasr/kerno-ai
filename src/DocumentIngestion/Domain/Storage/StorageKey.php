<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Storage;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Storage\Exception\InvalidStorageKey;

/**
 * Ruta relativa de un archivo dentro del almacenamiento de documentos:
 * "{department_id}/{document_id}/{nombre}". Se construye solo con ids y
 * nombres fijos, nunca con el nombre original del archivo, y el primer
 * segmento es siempre el departamento: el adaptador puede comprobar que no
 * se sale de su carpeta.
 */
final readonly class StorageKey implements \Stringable
{
    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
    private const string PATTERN = '#^('.self::UUID.')/('.self::UUID.')/([a-z0-9][a-z0-9_-]{0,63}\.[a-z0-9]{1,8})$#D';
    private const string ARTIFACT_NAME = '/^[a-z0-9][a-z0-9_-]{0,63}\.[a-z0-9]{1,8}$/D';

    public string $value;

    public function __construct(string $value)
    {
        if (1 !== preg_match(self::PATTERN, $value)) {
            throw InvalidStorageKey::fromValue($value);
        }

        $this->value = $value;
    }

    public static function forOriginal(OwningDepartmentId $departmentId, DocumentId $documentId, DocumentFormat $format): self
    {
        return new self(\sprintf('%s/%s/original.%s', $departmentId, $documentId, $format->extension()));
    }

    /**
     * Archivos derivados del original, por ejemplo el resultado de la
     * extracción que se guarda para no repetirla en un reintento.
     */
    public static function forArtifact(OwningDepartmentId $departmentId, DocumentId $documentId, string $name): self
    {
        if (1 !== preg_match(self::ARTIFACT_NAME, $name) || str_starts_with($name, 'original.')) {
            throw InvalidStorageKey::invalidArtifactName($name);
        }

        return new self(\sprintf('%s/%s/%s', $departmentId, $documentId, $name));
    }

    public function departmentId(): OwningDepartmentId
    {
        return new OwningDepartmentId(explode('/', $this->value, 2)[0]);
    }

    public function documentId(): DocumentId
    {
        return new DocumentId(explode('/', $this->value, 3)[1]);
    }

    public function fileName(): string
    {
        return explode('/', $this->value, 3)[2];
    }

    public function isOriginal(): bool
    {
        return str_starts_with($this->fileName(), 'original.');
    }

    public function belongsTo(OwningDepartmentId $departmentId, DocumentId $documentId): bool
    {
        return $this->departmentId()->equals($departmentId) && $this->documentId()->equals($documentId);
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
