<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\View;

final readonly class UserDepartmentView
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public bool $active,
    ) {
    }
}
