<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui;

use App\DocumentIngestion\Application\Source\SecretRedactor;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Domain\Source\ConnectionStatus;
use App\DocumentIngestion\Domain\Source\MappingStatus;
use App\DocumentIngestion\Domain\Source\SuspensionReason;
use App\DocumentIngestion\Domain\Source\SyncRunStatus;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class DocumentTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('document_status', static fn (DocumentStatus $status): string => DocumentLabels::status($status)),
            new TwigFilter('document_failure', static fn (?string $reason): string => DocumentLabels::failure($reason)),
            new TwigFilter('document_size', static fn (int $bytes): string => DocumentLabels::size($bytes)),
            new TwigFilter('document_source', SourceLabels::documentSource(...)),
            new TwigFilter('connection_status', static fn (ConnectionStatus $status): string => SourceLabels::connectionStatus($status)),
            new TwigFilter('mapping_status', static fn (MappingStatus $status): string => SourceLabels::mappingStatus($status)),
            new TwigFilter('suspension_reason', static fn (?SuspensionReason $reason): string => SourceLabels::suspensionReason($reason)),
            new TwigFilter('sync_status', static fn (?SyncRunStatus $status): string => SourceLabels::syncStatus($status)),
            new TwigFilter('sync_trigger', static fn (SyncTrigger $trigger): string => SourceLabels::trigger($trigger)),
            new TwigFilter('redact_secrets', SecretRedactor::redact(...)),
            new TwigFilter('tracked_status', static fn (TrackedFileStatus $status): string => SourceLabels::trackedStatus($status)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('remote_document_url', SourceLabels::remoteUrl(...)),
            new TwigFunction('remote_folder_url', SourceLabels::folderUrl(...)),
        ];
    }
}
