<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation\Exception;

use App\KnowledgeRetrieval\Domain\Conversation\MessageId;
use App\KnowledgeRetrieval\Domain\Conversation\MessageStatus;

final class InvalidMessageTransition extends \DomainException
{
    private function __construct(
        string $message,
        public readonly MessageStatus $from,
        public readonly MessageStatus $to,
    ) {
        parent::__construct($message);
    }

    public static function of(MessageId $id, MessageStatus $from, MessageStatus $to): self
    {
        return new self(
            \sprintf('El mensaje %s no puede pasar de "%s" a "%s".', $id, $from->value, $to->value),
            $from,
            $to,
        );
    }
}
