<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Query;

use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\User\View\UserView;
use App\Shared\Application\Bus\Query;

/**
 * @implements Query<UserView>
 */
final readonly class GetUser implements Query
{
    public function __construct(
        public SecurityContext $actor,
        public string $userId,
    ) {
    }
}
