<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Persistence\Doctrine\Type;

use App\IdentityAccess\Domain\User\UserId;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractUuidType;

/**
 * @extends AbstractUuidType<UserId>
 */
final class UserIdType extends AbstractUuidType
{
    protected function uuidClass(): string
    {
        return UserId::class;
    }
}
