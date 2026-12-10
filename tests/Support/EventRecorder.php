<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Application\Bus\Event;

final class EventRecorder
{
    /** @var list<Event> */
    private array $events = [];

    public function __invoke(Event $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return list<Event>
     */
    public function all(): array
    {
        return $this->events;
    }

    /**
     * @template T of Event
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    public function ofType(string $class): array
    {
        return array_values(array_filter($this->events, static fn (Event $e): bool => $e instanceof $class));
    }

    /**
     * @template T of Event
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function single(string $class): Event
    {
        $events = $this->ofType($class);
        if (1 !== \count($events)) {
            throw new \LogicException(\sprintf('Se esperaba un único %s y hay %d.', $class, \count($events)));
        }

        return $events[0];
    }

    public function clear(): void
    {
        $this->events = [];
    }
}
