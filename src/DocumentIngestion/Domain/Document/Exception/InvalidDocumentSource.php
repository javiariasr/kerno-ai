<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

final class InvalidDocumentSource extends \InvalidArgumentException
{
    public static function uploadIsNotAnImport(): self
    {
        return new self('Un documento subido a mano no se registra como importado.');
    }

    public static function invalidExternalId(string $externalId): self
    {
        return new self(\sprintf('"%s" no es un id externo válido (1 a 255 caracteres).', $externalId));
    }
}
