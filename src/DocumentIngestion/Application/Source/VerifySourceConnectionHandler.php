<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Event\SourceConnectionVerified;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionNotFound;
use App\DocumentIngestion\Domain\Source\RemoteDocumentSource;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceConnectionRepository;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Comprueba de nuevo las credenciales: si el proveedor las rechaza, la
 * conexión pasa a invalid y deja de sincronizarse; si las acepta, vuelve a
 * active. Un fallo transitorio no cambia nada y se relanza.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class VerifySourceConnectionHandler
{
    public function __construct(
        private SourceAccess $access,
        private SourceConnectionRepository $connections,
        private RemoteDocumentSource $source,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws AccessDenied             sin ROLE_ADMIN
     * @throws SourceConnectionNotFound
     * @throws RemoteSourceUnavailable
     */
    public function __invoke(VerifySourceConnection $command): void
    {
        SourceAccess::assertAdmin($command->actor);
        $connection = $this->access->connection(new SourceConnectionId($command->connectionId), mustBeActive: false);

        $error = null;
        try {
            $this->source->verifyConnection($connection);
        } catch (RemoteAccessDenied $e) {
            $error = $e->getMessage();
        }

        $now = $this->clock->now();
        null === $error ? $connection->markVerified($now) : $connection->markInvalid($error, $now);
        $this->connections->save($connection);

        $this->events->publish(new SourceConnectionVerified(
            $command->actor,
            $connection->id()->value,
            $connection->status()->value,
            $connection->lastError(),
            $now,
        ));
    }
}
