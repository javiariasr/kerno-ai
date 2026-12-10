<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Id;

use App\Shared\Application\Id\IdGenerator;
use Symfony\Component\Uid\Uuid;

/**
 * UUIDv7: ordenados por tiempo, así los índices btree de PostgreSQL crecen
 * por el final en lugar de fragmentarse como con UUIDv4.
 */
final readonly class UuidV7Generator implements IdGenerator
{
    public function next(): string
    {
        return Uuid::v7()->toRfc4122();
    }
}
