<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source;

enum SyncRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /**
     * Solo puede haber una ejecución activa por vinculación (D24).
     */
    public function isActive(): bool
    {
        return self::Queued === $this || self::Running === $this;
    }
}
