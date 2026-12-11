<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSyncRun;

/**
 * Una ejecución del escaneo de una vinculación: queued -> running ->
 * succeeded | failed. Puede fallar sin haber empezado (una ejecución en cola
 * que se da por colgada). La base de datos impide dos ejecuciones activas de
 * la misma vinculación (D24).
 */
final class SourceSyncRun
{
    private const int ERROR_MAX_LENGTH = 1000;

    private SyncRunStatus $status;
    private ?\DateTimeImmutable $startedAt = null;
    private ?\DateTimeImmutable $finishedAt = null;
    private int $filesSeen = 0;
    private int $filesNew = 0;
    private int $filesChanged = 0;
    private int $filesUnchanged = 0;
    private int $filesRemoved = 0;
    private int $filesSkipped = 0;
    private int $filesDuplicate = 0;
    private ?string $error = null;

    /**
     * @phpstan-ignore property.onlyWritten
     */
    private int $version = 1;

    private function __construct(
        private readonly SyncRunId $id,
        private readonly FolderMappingId $mappingId,
        private readonly SyncTrigger $trigger,
        private readonly ?SourceUserId $requestedBy,
        private readonly \DateTimeImmutable $queuedAt,
    ) {
        $this->status = SyncRunStatus::Queued;
    }

    public static function queue(
        SyncRunId $id,
        FolderMappingId $mappingId,
        SyncTrigger $trigger,
        ?SourceUserId $requestedBy,
        \DateTimeImmutable $now,
    ): self {
        if ($trigger->requiresRequester() && null === $requestedBy) {
            throw InvalidSyncRun::requesterRequired($trigger);
        }
        if (!$trigger->requiresRequester() && null !== $requestedBy) {
            throw InvalidSyncRun::requesterNotAllowed($trigger);
        }

        return new self($id, $mappingId, $trigger, $requestedBy, $now);
    }

    public function start(\DateTimeImmutable $now): void
    {
        $this->transitionTo(SyncRunStatus::Running, [SyncRunStatus::Queued]);
        $this->startedAt = $now;
    }

    public function succeed(SyncCounters $counters, \DateTimeImmutable $now): void
    {
        $this->transitionTo(SyncRunStatus::Succeeded, [SyncRunStatus::Running]);
        $this->setCounters($counters);
        $this->finishedAt = $now;
    }

    /**
     * @param SyncCounters|null $counters lo contado hasta el fallo, si llegó a escanear
     */
    public function fail(string $error, ?SyncCounters $counters, \DateTimeImmutable $now): void
    {
        $error = trim($error);
        if ('' === $error) {
            throw InvalidSyncRun::emptyError();
        }

        $this->transitionTo(SyncRunStatus::Failed, [SyncRunStatus::Queued, SyncRunStatus::Running]);
        if (null !== $counters) {
            $this->setCounters($counters);
        }
        $this->error = mb_substr($error, 0, self::ERROR_MAX_LENGTH);
        $this->finishedAt = $now;
    }

    /**
     * Activa desde hace más de timeoutSeconds (desde que empezó o, si no
     * llegó a empezar, desde que se puso en cola): el proceso que la llevaba
     * murió y bloquea nuevas sincronizaciones.
     */
    public function isStale(\DateTimeImmutable $now, int $timeoutSeconds): bool
    {
        if ($timeoutSeconds <= 0) {
            throw InvalidSyncRun::invalidTimeout($timeoutSeconds);
        }
        if (!$this->status->isActive()) {
            return false;
        }

        $since = $this->startedAt ?? $this->queuedAt;

        return $now->getTimestamp() - $since->getTimestamp() >= $timeoutSeconds;
    }

    public function id(): SyncRunId
    {
        return $this->id;
    }

    public function mappingId(): FolderMappingId
    {
        return $this->mappingId;
    }

    public function trigger(): SyncTrigger
    {
        return $this->trigger;
    }

    public function requestedBy(): ?SourceUserId
    {
        return $this->requestedBy;
    }

    public function status(): SyncRunStatus
    {
        return $this->status;
    }

    public function counters(): SyncCounters
    {
        return new SyncCounters(
            $this->filesSeen,
            $this->filesNew,
            $this->filesChanged,
            $this->filesUnchanged,
            $this->filesRemoved,
            $this->filesSkipped,
            $this->filesDuplicate,
        );
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function queuedAt(): \DateTimeImmutable
    {
        return $this->queuedAt;
    }

    public function startedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function finishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /**
     * @param list<SyncRunStatus> $allowedFrom
     */
    private function transitionTo(SyncRunStatus $target, array $allowedFrom): void
    {
        if (!\in_array($this->status, $allowedFrom, true)) {
            throw InvalidSourceTransition::ofRun($this->id, $this->status, $target);
        }

        $this->status = $target;
    }

    private function setCounters(SyncCounters $counters): void
    {
        $this->filesSeen = $counters->seen;
        $this->filesNew = $counters->new;
        $this->filesChanged = $counters->changed;
        $this->filesUnchanged = $counters->unchanged;
        $this->filesRemoved = $counters->removed;
        $this->filesSkipped = $counters->skipped;
        $this->filesDuplicate = $counters->duplicates;
    }
}
