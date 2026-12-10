<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Security\Voter;

use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Infrastructure\Security\SecurityUser;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * isGranted('DEPARTMENT_ACCESS', $departmentId). Decide solo por la
 * pertenencia a departamentos activos: ROLE_ADMIN no concede acceso.
 *
 * @extends Voter<string, string>
 */
final class DepartmentAccessVoter extends Voter
{
    public const string ATTRIBUTE = 'DEPARTMENT_ACCESS';

    public function __construct(
        private readonly SecurityContextProvider $contexts,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::ATTRIBUTE === $attribute && \is_string($subject);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof SecurityUser) {
            $vote?->addReason('No hay un usuario autenticado.');

            return false;
        }

        try {
            $context = $this->contextFor($user);
        } catch (NotAuthenticated $e) {
            $vote?->addReason($e->getMessage());

            return false;
        }

        $granted = $context->hasDepartment($subject);
        $vote?->addReason(\sprintf('El usuario %s pertenece al departamento %s.', $granted ? 'sí' : 'no', $subject));

        return $granted;
    }

    /**
     * Reutiliza el contexto de la petición si el token es el del usuario en
     * curso; si se vota con otro token, lo construye para ese usuario.
     */
    private function contextFor(SecurityUser $user): SecurityContext
    {
        try {
            $current = $this->contexts->current();
            if ($current->isUser($user->id())) {
                return $current;
            }
        } catch (NotAuthenticated) {
        }

        return $this->contexts->forUser($user->id());
    }
}
