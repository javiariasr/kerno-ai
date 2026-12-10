<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Department\View;

final readonly class DepartmentView
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public bool $active,
        public int $memberCount,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }
}
