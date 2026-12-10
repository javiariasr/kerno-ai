<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Bus;

use App\Shared\Infrastructure\Bus\MessengerCommandBus;
use App\Shared\Infrastructure\Bus\MessengerEventBus;
use App\Shared\Infrastructure\Bus\MessengerQueryBus;
use App\Tests\Unit\Shared\Infrastructure\Bus\Fixture\DoSomething;
use App\Tests\Unit\Shared\Infrastructure\Bus\Fixture\PingQuery;
use App\Tests\Unit\Shared\Infrastructure\Bus\Fixture\SomethingHappened;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * Los buses se montan igual que en config/packages/messenger.yaml
 * (unwrap_exceptions y allow_no_handlers en el de eventos), sin kernel.
 */
final class MessengerBusesTest extends TestCase
{
    public function testQueryBusReturnsTheHandlerResult(): void
    {
        $bus = new MessengerQueryBus(self::bus([PingQuery::class => [static fn (PingQuery $q): string => 'pong']]));

        self::assertSame('pong', $bus->ask(new PingQuery()));
    }

    public function testQueryBusRejectsMoreThanOneHandler(): void
    {
        $bus = new MessengerQueryBus(self::bus([PingQuery::class => [
            // Messenger identifica los handlers por nombre y todas las closures
            // se llaman "Closure": sin alias, el segundo se descartaría.
            new HandlerDescriptor(static fn (PingQuery $q): string => 'a', ['alias' => 'a']),
            new HandlerDescriptor(static fn (PingQuery $q): string => 'b', ['alias' => 'b']),
        ]]));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('exactamente un handler y tiene 2');

        $bus->ask(new PingQuery());
    }

    public function testCommandBusRethrowsTheOriginalHandlerException(): void
    {
        $bus = new MessengerCommandBus(self::bus([DoSomething::class => [
            static function (DoSomething $c): never {
                throw new \DomainException('regla de negocio');
            },
        ]]));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('regla de negocio');

        $bus->dispatch(new DoSomething());
    }

    public function testEventBusDeliversEveryEventToItsSubscribers(): void
    {
        $received = 0;
        $bus = new MessengerEventBus(self::bus([SomethingHappened::class => [
            static function (SomethingHappened $e) use (&$received): void {
                ++$received;
            },
        ]], allowNoHandlers: true));

        $bus->publish(new SomethingHappened(), new SomethingHappened());

        self::assertSame(2, $received);
    }

    public function testEventBusAcceptsEventsWithoutSubscribers(): void
    {
        $bus = new MessengerEventBus(self::bus([], allowNoHandlers: true));

        $bus->publish(new SomethingHappened());

        $this->addToAssertionCount(1);
    }

    /**
     * @param array<class-string, list<callable|HandlerDescriptor>> $handlers
     */
    private static function bus(array $handlers, bool $allowNoHandlers = false): MessageBus
    {
        return new MessageBus(
            [new HandleMessageMiddleware(new HandlersLocator($handlers), $allowNoHandlers)],
            unwrapExceptions: true,
        );
    }
}
