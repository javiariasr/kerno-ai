<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User;

/**
 * Filtros del listado de usuarios. Los valores fuera de rango se ajustan en
 * lugar de fallar, porque llegan de la URL.
 */
final readonly class UserSearchCriteria
{
    public const int MAX_PER_PAGE = 100;

    public string $text;
    public int $page;
    public int $perPage;

    public function __construct(
        string $text = '',
        public ?string $departmentId = null,
        public ?string $role = null,
        public ?bool $active = null,
        int $page = 1,
        int $perPage = 25,
    ) {
        $this->text = trim($text);
        $this->page = max(1, $page);
        $this->perPage = min(self::MAX_PER_PAGE, max(1, $perPage));
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }
}
