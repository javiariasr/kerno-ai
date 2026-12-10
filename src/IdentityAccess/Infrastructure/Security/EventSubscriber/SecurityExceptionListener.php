<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Security\EventSubscriber;

use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Traduce las excepciones de seguridad de Application a la excepción de
 * Symfony, para que el firewall responda igual que con access_control:
 * redirección al login si no hay sesión y 403 si la hay. La prioridad 2 lo
 * ejecuta antes que el ExceptionListener del firewall (prioridad 1).
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 2)]
final readonly class SecurityExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if ($exception instanceof NotAuthenticated || $exception instanceof AccessDenied) {
            $event->setThrowable(new AccessDeniedException($exception->getMessage(), $exception));
        }
    }
}
