<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Security\EventSubscriber;

use App\IdentityAccess\Application\Event\UserLoggedIn;
use App\IdentityAccess\Application\Event\UserLoginFailed;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\IdentityAccess\Infrastructure\Security\SecurityUser;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Publica los inicios de sesión como eventos de integración de IdentityAccess
 * para que otros módulos (auditoría) no dependan de Symfony Security.
 */
final readonly class LoginEventsSubscriber
{
    private const int MAX_TEXT_LENGTH = 255;

    /**
     * Motivo estable para auditoría. Se recorre la cadena de excepciones
     * porque Symfony envuelve el error real en BadCredentialsException para
     * no revelar si el usuario existe.
     *
     * @var array<class-string<\Throwable>, string>
     */
    private const array REASONS = [
        TooManyLoginAttemptsAuthenticationException::class => 'too_many_attempts',
        InvalidCsrfTokenException::class => 'invalid_csrf_token',
        AccountStatusException::class => 'account_disabled',
        UserNotFoundException::class => 'unknown_user',
        BadCredentialsException::class => 'invalid_credentials',
    ];

    public function __construct(
        private EventBus $events,
        private SecurityContextProvider $contexts,
        private Clock $clock,
    ) {
    }

    #[AsEventListener]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof SecurityUser) {
            return;
        }

        $request = $event->getRequest();
        $this->events->publish(new UserLoggedIn(
            $this->contexts->forUser($user->id()),
            $request->getClientIp(),
            self::userAgent($request),
            $this->clock->now(),
        ));
    }

    #[AsEventListener]
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        $passport = $event->getPassport();
        $identifier = null !== $passport && $passport->hasBadge(UserBadge::class)
            ? $passport->getBadge(UserBadge::class)?->getUserIdentifier()
            : $request->getPayload()->getString('email');

        $this->events->publish(new UserLoginFailed(
            mb_substr(trim((string) $identifier), 0, self::MAX_TEXT_LENGTH),
            self::reason($event->getException()),
            $request->getClientIp(),
            self::userAgent($request),
            $this->clock->now(),
        ));
    }

    private static function reason(\Throwable $exception): string
    {
        $chain = [];
        for ($e = $exception; null !== $e; $e = $e->getPrevious()) {
            $chain[] = $e;
        }

        foreach (self::REASONS as $class => $reason) {
            foreach ($chain as $e) {
                if ($e instanceof $class) {
                    return $reason;
                }
            }
        }

        return 'authentication_error';
    }

    private static function userAgent(Request $request): ?string
    {
        $userAgent = $request->headers->get('User-Agent');

        return null === $userAgent ? null : mb_substr($userAgent, 0, self::MAX_TEXT_LENGTH);
    }
}
