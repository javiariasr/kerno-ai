<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Command\DocumentAccess;
use App\DocumentIngestion\Application\Event\FolderLinked;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Source\Exception\FolderAlreadyLinked;
use App\DocumentIngestion\Domain\Source\Exception\InactiveSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionNotFound;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMapping;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMappingRepository;
use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\RemoteDocumentSource;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SourceConnectionId;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Antes de vincular comprueba que la cuenta de servicio ve la carpeta (y
 * que es una carpeta fuera de la papelera). Quien vincula pasa a ser el
 * propietario (D13). La misma carpeta no se vincula dos veces al mismo
 * departamento (D20).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class LinkFolderHandler
{
    public function __construct(
        private SourceAccess $access,
        private FolderDepartmentMappingRepository $mappings,
        private RemoteDocumentSource $source,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws AccessDenied             sin ROLE_MANAGER o fuera del departamento
     * @throws SourceConnectionNotFound
     * @throws InactiveSourceConnection
     * @throws RemoteAccessDenied       la cuenta no ve la carpeta
     * @throws RemoteSourceUnavailable
     * @throws FolderAlreadyLinked
     */
    public function __invoke(LinkFolder $command): void
    {
        DocumentAccess::assertCanManageDepartment($command->actor, $command->departmentId);
        $connection = $this->access->connection(new SourceConnectionId($command->connectionId));

        $folder = $this->source->describeFolder($connection, new RemoteId($command->folderId));

        $now = $this->clock->now();
        $mapping = FolderDepartmentMapping::link(
            new FolderMappingId($command->mappingId),
            $connection->id(),
            $folder,
            new OwningDepartmentId($command->departmentId),
            new SourceUserId($command->actor->userId),
            $now,
        );
        $this->mappings->save($mapping);

        $this->events->publish(new FolderLinked(
            $command->actor,
            $mapping->id()->value,
            $connection->id()->value,
            $mapping->departmentId()->value,
            $folder->id->value,
            $folder->name,
            $now,
        ));
    }
}
