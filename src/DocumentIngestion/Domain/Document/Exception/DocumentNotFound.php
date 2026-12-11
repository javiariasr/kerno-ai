<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

use App\DocumentIngestion\Domain\Document\DocumentId;

final class DocumentNotFound extends \DomainException
{
    public static function withId(DocumentId $id): self
    {
        return new self(\sprintf('No existe el documento %s.', $id));
    }
}
