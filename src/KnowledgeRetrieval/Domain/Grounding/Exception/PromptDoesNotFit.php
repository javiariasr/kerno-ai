<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Grounding\Exception;

final class PromptDoesNotFit extends \DomainException
{
    public static function noRoomForSources(int $available): self
    {
        return new self(\sprintf('Con %d tokens disponibles no cabe ninguna fuente en el prompt.', max(0, $available)));
    }
}
