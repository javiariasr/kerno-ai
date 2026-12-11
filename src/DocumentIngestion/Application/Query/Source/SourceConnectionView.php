<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Query\Source;

use App\DocumentIngestion\Domain\Source\ConnectionStatus;
use App\DocumentIngestion\Domain\Source\SourceProvider;

/**
 * Sin las credenciales: ni cifradas salen de la base de datos en una
 * lectura para la interfaz (D14).
 */
final readonly class SourceConnectionView
{
    public function __construct(
        public string $id,
        public SourceProvider $provider,
        public string $name,
        public string $principalEmail,
        public ConnectionStatus $status,
        public \DateTimeImmutable $lastCheckedAt,
        public ?string $lastError,
        public string $createdBy,
        public string $creatorName,
        public \DateTimeImmutable $createdAt,
        public int $mappingCount,
    ) {
    }
}
