<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * persist + flush dentro de un savepoint, como DoctrineDocumentRepository:
 * así se detecta en el repositorio la violación de un índice único (y se
 * traduce a la excepción de dominio) sin dejar inutilizable la transacción
 * del caso de uso.
 */
final readonly class SavepointFlusher
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array<string, \Closure(): \Throwable> $onUniqueViolation nombre del índice => excepción que se lanza en su lugar
     */
    public function save(object $entity, array $onUniqueViolation = []): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->entityManager->persist($entity);
            $this->entityManager->flush();
            $connection->commit();
        } catch (UniqueConstraintViolationException $e) {
            $connection->rollBack();

            foreach ($onUniqueViolation as $index => $exception) {
                if (str_contains($e->getMessage(), $index)) {
                    throw $exception();
                }
            }

            throw $e;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }
}
