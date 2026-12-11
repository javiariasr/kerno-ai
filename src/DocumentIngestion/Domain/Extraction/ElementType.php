<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Extraction;

enum ElementType: string
{
    case Heading = 'heading';
    case Paragraph = 'paragraph';
    case ListItem = 'list_item';
    case Table = 'table';
    case Caption = 'caption';
}
