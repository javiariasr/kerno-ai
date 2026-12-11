<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Source;

use App\DocumentIngestion\Application\Event\FolderMappingChanged;
use App\DocumentIngestion\Domain\Source\Exception\FolderMappingNotFound;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\FolderDepartmentMappingRepository;
use App\DocumentIngestion\Domain\Source\SourceUserId;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\Shared\Application\Bus\EventBus;
use App\Shared\Domain\Clock\Clock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Pausar, reanudar y asumir una vinculación: ROLE_MANAGER del departamento.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeMappingHandler
{
    public function __construct(
        private SourceAccess $access,
        private FolderDepartmentMappingRepository $mappings,
        private Clock $clock,
        private EventBus $events,
    ) {
    }

    /**
     * @throws AccessDenied
     * @throws FolderMappingNotFound
     * @throws InvalidSourceTransition reanudar una vinculación suspendida
     */
    public function __invoke(PauseMapping|ResumeMapping|AdoptMapping $command): void
    {
        $mapping = $this->access->manageableMapping($command->actor, $command->mappingId);
        $previousOwner = $mapping->ownerId();
        $now = $this->clock->now();

        $change = match (true) {
            $command instanceof PauseMapping => FolderMappingChanged::PAUSED,
            $command instanceof ResumeMapping => FolderMappingChanged::RESUMED,
            $command instanceof AdoptMapping => FolderMappingChanged::ADOPTED,
        };
        match ($change) {
            FolderMappingChanged::PAUSED => $mapping->pause($now),
            FolderMappingChanged::RESUMED => $mapping->resume($now),
            default => $mapping->adopt(new SourceUserId($command->actor->userId), $now),
        };
        $this->mappings->save($mapping);

        $this->events->publish(new FolderMappingChanged(
            $command->actor,
            $mapping->id()->value,
            $mapping->departmentId()->value,
            $change,
            $mapping->status()->value,
            $mapping->ownerId()->value,
            $previousOwner->equals($mapping->ownerId()) ? null : $previousOwner->value,
            $now,
        ));
    }
}
