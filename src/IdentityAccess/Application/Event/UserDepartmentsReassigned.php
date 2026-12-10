<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Event;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Event;

/**
 * Cambio en el conjunto de departamentos de un usuario. Las listas están
 * ordenadas y sin duplicados.
 */
final readonly class UserDepartmentsReassigned implements Event
{
    /**
     * @param list<string> $previousDepartmentIds
     * @param list<string> $newDepartmentIds
     */
    public function __construct(
        public SecurityContext $actor,
        public string $userId,
        public array $previousDepartmentIds,
        public array $newDepartmentIds,
        public \DateTimeImmutable $occurredAt,
    ) {
    }

    /**
     * @return list<string>
     */
    public function addedDepartmentIds(): array
    {
        return array_values(array_diff($this->newDepartmentIds, $this->previousDepartmentIds));
    }

    /**
     * @return list<string>
     */
    public function removedDepartmentIds(): array
    {
        return array_values(array_diff($this->previousDepartmentIds, $this->newDepartmentIds));
    }
}
