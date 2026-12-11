<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\FolderMappingId;
use App\DocumentIngestion\Domain\Source\MappingStatus;
use App\DocumentIngestion\Domain\Source\RemoteId;
use App\DocumentIngestion\Domain\Source\SyncRunId;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;

final class InvalidSourceTransition extends \DomainException
{
    public static function ofMapping(FolderMappingId $id, MappingStatus $from, string $action): self
    {
        return new self(\sprintf('La vinculación %s en estado "%s" no admite la acción "%s".', $id, $from->value, $action));
    }

    public static function ofRun(SyncRunId $id, SyncRunStatus $from, SyncRunStatus $to): self
    {
        return new self(\sprintf('La sincronización %s no puede pasar de "%s" a "%s".', $id, $from->value, $to->value));
    }

    public static function ofTrackedFile(RemoteId $externalId, TrackedFileStatus $from, string $action): self
    {
        return new self(\sprintf('El archivo remoto %s en estado "%s" no admite la acción "%s".', $externalId, $from->value, $action));
    }
}
