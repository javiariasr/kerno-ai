<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Application\Bus\Event;

final class EventRecorder
{
    /** @var list<Event> */
    private array $events = [];

    /** @var class-string<Event>|null */
    private ?string $failOn = null;

    public function __invoke(Event $event): void
    {
        $this->events[] = $event;

        if (null !== $this->failOn && $event instanceof $this->failOn) {
            throw new \RuntimeException(\sprintf('Fallo simulado al publicar %s.', $event::class));
        }
    }

    /**
     * Hace fallar la publicación de ese tipo de evento cuando los demás
     * suscriptores ya han actuado: Messenger ejecuta antes los handlers de la
     * clase concreta que los de sus interfaces, y este escucha la interfaz
     * Event (la prioridad -100 lo deja también tras otros handlers de Event).
     * Sirve para comprobar que su trabajo se deshace con el comando.
     *
     * @param class-string<Event> $class
     */
    public function failOn(string $class): void
    {
        $this->failOn = $class;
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
