<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Permite declarar SecurityContext como argumento de cualquier controlador,
 * de este módulo o de otros. Sin sesión lanza NotAuthenticated, que
 * SecurityExceptionListener convierte en una redirección al login.
 */
final readonly class SecurityContextValueResolver implements ValueResolverInterface
{
    public function __construct(
        private SecurityContextProvider $contexts,
    ) {
    }

    /**
     * @return iterable<SecurityContext|null>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (SecurityContext::class !== $argument->getType()) {
            return [];
        }

        try {
            return [$this->contexts->current()];
        } catch (NotAuthenticated $e) {
            if ($argument->isNullable()) {
                return [null];
            }

            throw $e;
        }
    }
}
