<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Persistence\Doctrine;

use App\IdentityAccess\Domain\User\Email;
use App\IdentityAccess\Domain\User\User;
use App\IdentityAccess\Domain\User\UserId;
use App\IdentityAccess\Domain\User\UserRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * save() solo registra el agregado: el flush lo hace el middleware
 * doctrine_transaction del command.bus al terminar el caso de uso.
 */
final readonly class DoctrineUserRepository implements UserRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(User $user): void
    {
        $this->entityManager->persist($user);
    }

    public function ofId(UserId $id): ?User
    {
        return $this->entityManager->find(User::class, $id);
    }

    public function ofEmail(Email $email): ?User
    {
        return $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
    }
}
