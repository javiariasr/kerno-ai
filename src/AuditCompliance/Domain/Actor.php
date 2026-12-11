<?php

declare(strict_types=1);

namespace App\AuditCompliance\Domain;

use App\AuditCompliance\Domain\Exception\InvalidAuditEntry;

/**
 * Quién hizo la acción, tal como era en ese momento. Los departamentos son
 * una copia: si después cambian, el registro sigue mostrando los de entonces.
 * Sin usuario (userId null) es una acción de sistema o un intento anónimo.
 */
final readonly class Actor
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    /**
     * @param list<string> $departmentIdsSnapshot
     */
    private function __construct(
        public ?string $userId,
        public ?string $email,
        public array $departmentIdsSnapshot,
    ) {
    }

    /**
     * @param list<string> $departmentIds
     */
    public static function user(string $userId, string $email, array $departmentIds): self
    {
        $userId = strtolower($userId);
        if (1 !== preg_match(self::UUID_PATTERN, $userId)) {
            throw InvalidAuditEntry::invalidActor($userId);
        }

        $ids = array_values(array_unique(array_map('strtolower', $departmentIds)));
        sort($ids);

        return new self($userId, $email, $ids);
    }

    /**
     * Acciones sin usuario autenticado: tareas de consola o intentos de login.
     */
    public static function anonymous(): self
    {
        return new self(null, null, []);
    }

    public function isAnonymous(): bool
    {
        return null === $this->userId;
    }
}
