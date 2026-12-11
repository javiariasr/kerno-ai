<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Persistence\Doctrine\Type;

use App\DocumentIngestion\Domain\Document\FileName;
use App\Shared\Infrastructure\Persistence\Doctrine\Type\AbstractStringValueType;

/**
 * @extends AbstractStringValueType<FileName>
 */
final class FileNameType extends AbstractStringValueType
{
    protected function valueClass(): string
    {
        return FileName::class;
    }

    protected function fromString(string $value): FileName
    {
        return new FileName($value);
    }

    protected function toString(object $value): string
    {
        return $value->value;
    }
}
