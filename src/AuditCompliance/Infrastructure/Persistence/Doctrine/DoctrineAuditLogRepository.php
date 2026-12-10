<?php

declare(strict_types=1);

namespace App\AuditCompliance\Infrastructure\Persistence\Doctrine;

use App\AuditCompliance\Domain\AuditLog;
use App\AuditCompliance\Domain\AuditLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Escribe con un INSERT inmediato sobre la conexión del EntityManager en
 * lugar de persist() + flush():
 * - dentro de la transacción del command.bus la fila forma parte de ella y
 *   se deshace si el caso de uso falla;
 * - fuera de una transacción (login) se confirma al momento;
 * - no hace flush() de otras entidades pendientes ni depende de
 *   isTransactionActive(), que en tests siempre es true por DAMA.
 */
final readonly class DoctrineAuditLogRepository implements AuditLogRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function append(AuditLog $entry): void
    {
        $metadata = $entry->metadata();

        $this->entityManager->getConnection()->insert(
            'audit_logs',
            [
                'event_id' => $entry->eventId()->value,
                'timestamp_utc' => $entry->timestampUtc(),
                'user_id' => $entry->userId(),
                'user_email' => $entry->userEmail(),
                'department_ids_snapshot' => $entry->departmentIdsSnapshot(),
                'action_type' => $entry->actionType()->value,
                'resource_id' => $entry->resourceId(),
                // {} y no [] cuando no hay datos: metadata_json es siempre un objeto.
                'metadata_json' => [] === $metadata ? new \stdClass() : $metadata,
            ],
            [
                'timestamp_utc' => Types::DATETIMETZ_IMMUTABLE,
                'department_ids_snapshot' => Types::JSON,
                'metadata_json' => Types::JSON,
            ],
        );
    }
}
