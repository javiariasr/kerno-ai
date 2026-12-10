<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\View;

final readonly class UserView
{
    /**
     * @param list<UserDepartmentView> $departments ordenados por código
     */
    public function __construct(
        public string $id,
        public string $email,
        public string $fullName,
        public string $role,
        public bool $active,
        public array $departments,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }
}
