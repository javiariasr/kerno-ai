<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Command;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;

final readonly class ResetUserPassword implements Command
{
    public function __construct(
        public SecurityContext $actor,
        public string $userId,
        #[\SensitiveParameter]
        public string $plainPassword,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['plainPassword' => '***'] + get_object_vars($this);
    }
}
