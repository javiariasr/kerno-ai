<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\View;

final readonly class UserPage
{
    /**
     * @param list<UserView> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    public function pageCount(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }
}
