<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Event\SourceConnectionRegistered;
use App\DocumentIngestion\Domain\Source\EncryptedCredentials;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionAlreadyExists;
use App\DocumentIngestion\Domain\Source\RemoteDocumentSource;
use App\DocumentIngestion\Domain\Source\SourceConnection;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceConnectionRepository;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Solo se guarda una conexión cuyas credenciales acepta el proveedor.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RegisterSourceConnectionHandler
{
    public function __construct(
        private SourceConnectionRepository $connections,
        private RemoteDocumentSource $source,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws AccessDenied                  sin ROLE_ADMIN
     * @throws RemoteAccessDenied            el proveedor rechaza las credenciales
     * @throws RemoteSourceUnavailable
     * @throws SourceConnectionAlreadyExists
     */
    public function __invoke(RegisterSourceConnection $command): void
    {
        SourceAccess::assertAdmin($command->actor);

        $provider = SourceProvider::from($command->provider);
        $now = $this->clock->now();
        $connection = SourceConnection::register(
            new SourceConnectionId($command->connectionId),
            $provider,
            $command->name,
            new EncryptedCredentials($command->encryptedCredentials),
            $command->principalEmail,
            new SourceUserId($command->actor->userId),
            $now,
        );

        if (!$this->source->supports($provider)) {
            throw RemoteSourceUnavailable::because(\sprintf('No hay conector para %s.', $provider->value));
        }
        $this->source->verifyConnection($connection);

        $this->connections->save($connection);
        $this->events->publish(new SourceConnectionRegistered(
            $command->actor,
            $connection->id()->value,
            $provider->value,
            $connection->name(),
            $connection->principalEmail(),
            $now,
        ));
    }
}
