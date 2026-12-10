<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Bus;

use App\Shared\Application\Bus\Query;
use App\Shared\Application\Bus\QueryBus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final readonly class MessengerQueryBus implements QueryBus
{
    public function __construct(
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $bus,
    ) {
    }

    public function ask(Query $query): mixed
    {
        $handled = $this->bus->dispatch($query)->all(HandledStamp::class);

        // Con dos handlers el resultado dependería del orden de registro.
        if (1 !== \count($handled)) {
            throw new \LogicException(\sprintf('La query %s debe tener exactamente un handler y tiene %d.', $query::class, \count($handled)));
        }

        return $handled[0]->getResult();
    }
}
