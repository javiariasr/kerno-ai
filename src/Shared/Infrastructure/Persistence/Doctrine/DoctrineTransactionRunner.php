<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine;

use App\Shared\Application\Transaction\TransactionRunner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Sigue el mismo esquema que el middleware doctrine_transaction de Messenger
 * y no usa EntityManager::wrapInTransaction(), que cierra el EntityManager
 * ante cualquier excepción: en el worker, una excepción de dominio dejaría el
 * EntityManager inservible para registrar después el fallo del documento.
 */
final readonly class DoctrineTransactionRunner implements TransactionRunner
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function run(callable $operation): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        $committed = false;
        try {
            $result = $operation();
            $this->entityManager->flush();
            $connection->commit();
            $committed = true;

            return $result;
        } finally {
            if (!$committed && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }
}
