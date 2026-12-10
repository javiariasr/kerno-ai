<?php

declare(strict_types=1);

namespace App\AuditCompliance\Domain;

use App\AuditCompliance\Domain\Exception\InvalidAuditEntry;

/**
 * Registro de auditoría de solo inserción. No tiene métodos que lo
 * modifiquen; la base de datos bloquea además UPDATE, DELETE y TRUNCATE.
 */
final class AuditLog
{
    /**
     * @param list<string>         $departmentIdsSnapshot
     * @param array<string, mixed> $metadata
     */
    private function __construct(
        private readonly AuditEventId $eventId,
        private readonly \DateTimeImmutable $timestampUtc,
        private readonly ?string $userId,
        private readonly ?string $userEmail,
        private readonly array $departmentIdsSnapshot,
        private readonly ActionType $actionType,
        private readonly ?string $resourceId,
        private readonly array $metadata,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function record(
        AuditEventId $eventId,
        \DateTimeImmutable $occurredAt,
        Actor $actor,
        ActionType $actionType,
        ?string $resourceId,
        array $metadata = [],
    ): self {
        // Se valida aquí y no al escribir: un registro que no se puede guardar
        // debe fallar dentro del caso de uso, antes de confirmar nada.
        try {
            json_encode($metadata, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw InvalidAuditEntry::metadataNotSerializable($e);
        }

        return new self(
            $eventId,
            $occurredAt->setTimezone(new \DateTimeZone('UTC')),
            $actor->userId,
            $actor->email,
            $actor->departmentIdsSnapshot,
            $actionType,
            $resourceId,
            $metadata,
        );
    }

    public function eventId(): AuditEventId
    {
        return $this->eventId;
    }

    public function timestampUtc(): \DateTimeImmutable
    {
        return $this->timestampUtc;
    }

    public function actor(): Actor
    {
        return null === $this->userId || null === $this->userEmail
            ? Actor::anonymous()
            : Actor::user($this->userId, $this->userEmail, $this->departmentIdsSnapshot);
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function userEmail(): ?string
    {
        return $this->userEmail;
    }

    /**
     * @return list<string>
     */
    public function departmentIdsSnapshot(): array
    {
        return $this->departmentIdsSnapshot;
    }

    public function actionType(): ActionType
    {
        return $this->actionType;
    }

    public function resourceId(): ?string
    {
        return $this->resourceId;
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        return $this->metadata;
    }
}
