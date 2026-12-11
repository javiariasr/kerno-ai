<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine;

use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionAlreadyExists;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceConnectionRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineSourceConnectionRepository implements SourceConnectionRepository
{
    private SavepointFlusher $flusher;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
        $this->flusher = new SavepointFlusher($entityManager);
    }

    public function save(SourceConnection $connection): void
    {
        $this->flusher->save($connection, [
            'uniq_source_connections_principal' => static fn () => SourceConnectionAlreadyExists::forPrincipal($connection->provider(), $connection->principalEmail()),
        ]);
    }

    public function ofId(SourceConnectionId $id): ?SourceConnection
    {
        return $this->entityManager->find(SourceConnection::class, $id);
    }
}
