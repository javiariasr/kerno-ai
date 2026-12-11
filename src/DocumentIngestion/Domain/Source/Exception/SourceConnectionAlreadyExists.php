<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Source\Exception;

use App\DocumentIngestion\Domain\Source\SourceProvider;

final class SourceConnectionAlreadyExists extends \DomainException
{
    public static function forPrincipal(SourceProvider $provider, string $principalEmail): self
    {
        return new self(\sprintf('Ya existe una conexión de %s con la cuenta %s.', $provider->value, $principalEmail));
    }
}
