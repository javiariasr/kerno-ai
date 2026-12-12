<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Grounding;

use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;

/**
 * Pregunta anterior y su respuesta, para que el modelo entienda una de
 * seguimiento. departmentIds son los de las fuentes de esa respuesta: lo que
 * se escriba a partir de ella puede contener datos suyos.
 */
final readonly class ConversationTurn
{
    /**
     * @param list<SourceDepartmentId> $departmentIds
     */
    public function __construct(
        public string $question,
        public string $answer,
        public array $departmentIds,
    ) {
    }
}
