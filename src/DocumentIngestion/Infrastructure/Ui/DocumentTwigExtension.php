<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui;

use App\DocumentIngestion\Domain\Document\DocumentStatus;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class DocumentTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('document_status', static fn (DocumentStatus $status): string => DocumentLabels::status($status)),
            new TwigFilter('document_failure', static fn (?string $reason): string => DocumentLabels::failure($reason)),
            new TwigFilter('document_size', static fn (int $bytes): string => DocumentLabels::size($bytes)),
        ];
    }
}
