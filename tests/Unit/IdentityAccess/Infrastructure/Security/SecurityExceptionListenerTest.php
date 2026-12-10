<?php

declare(strict_types=1);

namespace App\Tests\Unit\IdentityAccess\Infrastructure\Security;

use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\Exception\NotAuthenticated;
use App\IdentityAccess\Infrastructure\Security\EventSubscriber\SecurityExceptionListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class SecurityExceptionListenerTest extends TestCase
{
    public function testTranslatesApplicationSecurityExceptions(): void
    {
        foreach ([NotAuthenticated::noSession(), new AccessDenied('no')] as $exception) {
            $event = $this->event($exception);

            (new SecurityExceptionListener())($event);

            self::assertInstanceOf(AccessDeniedException::class, $event->getThrowable());
            self::assertSame($exception, $event->getThrowable()->getPrevious());
        }
    }

    public function testLeavesOtherExceptionsUntouched(): void
    {
        $exception = new \RuntimeException('otro');
        $event = $this->event($exception);

        (new SecurityExceptionListener())($event);

        self::assertSame($exception, $event->getThrowable());
    }

    private function event(\Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $exception);
    }
}
