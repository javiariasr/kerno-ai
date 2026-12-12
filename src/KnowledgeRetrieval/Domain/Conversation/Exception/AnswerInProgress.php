<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation\Exception;

/**
 * Cada usuario puede tener una sola respuesta generándose a la vez.
 */
final class AnswerInProgress extends \DomainException
{
    public static function create(): self
    {
        return new self('Ya hay una respuesta en curso. Espera a que termine o cancélala antes de hacer otra pregunta.');
    }
}
