<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;

/**
 * Carpeta remota tal como la describe el proveedor. driveId es la unidad
 * compartida que la contiene, o null si está en "Mi unidad".
 */
final readonly class RemoteFolder
{
    public const int MAX_NAME_LENGTH = 255;

    public string $name;

    public function __construct(
        public RemoteId $id,
        string $name,
        public ?RemoteId $driveId = null,
    ) {
        $this->name = self::normalizeName($name);
    }

    public static function normalizeName(string $name): string
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ('' === $normalized || !mb_check_encoding($normalized, 'UTF-8')) {
            throw InvalidRemoteReference::invalidFolderName($name);
        }

        return mb_substr($normalized, 0, self::MAX_NAME_LENGTH);
    }
}
