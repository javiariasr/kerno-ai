<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document\Exception;

use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\DocumentStatus;

final class InvalidStatusTransition extends \DomainException
{
    private function __construct(
        string $message,
        public readonly DocumentStatus $from,
        public readonly DocumentStatus $to,
    ) {
        parent::__construct($message);
    }

    public static function of(DocumentId $id, DocumentStatus $from, DocumentStatus $to): self
    {
        return new self(
            \sprintf('El documento %s no puede pasar de "%s" a "%s".', $id, $from->value, $to->value),
            $from,
            $to,
        );
    }
}
