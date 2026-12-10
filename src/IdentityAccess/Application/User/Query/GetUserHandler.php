<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\User\Query;

use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\User\UserReadModel;
use App\IdentityAccess\Application\User\View\UserView;
use App\IdentityAccess\Domain\User\Exception\UserNotFound;
use App\IdentityAccess\Domain\User\UserId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetUserHandler
{
    public function __construct(
        private UserReadModel $users,
    ) {
    }

    public function __invoke(GetUser $query): UserView
    {
        $query->actor->isAdmin() || throw AccessDenied::adminRequired($query->actor);

        $id = new UserId($query->userId);

        return $this->users->byId($id->value) ?? throw UserNotFound::withId($id);
    }
}
