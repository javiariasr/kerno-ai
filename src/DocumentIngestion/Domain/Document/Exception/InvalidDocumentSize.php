<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

final class InvalidDocumentSize extends \DomainException
{
    public static function empty(): self
    {
        return new self('El archivo está vacío.');
    }

    public static function tooLarge(int $sizeBytes, int $maxBytes): self
    {
        return new self(\sprintf('El archivo ocupa %d bytes y el máximo es %d (%d MB).', $sizeBytes, $maxBytes, intdiv($maxBytes, 1024 * 1024)));
    }
}
