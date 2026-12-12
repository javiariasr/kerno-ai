<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ui;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class ChatTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('chat_source_type', ChatLabels::sourceType(...))];
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('chat_drive_url', ChatLabels::driveUrl(...))];
    }
}
