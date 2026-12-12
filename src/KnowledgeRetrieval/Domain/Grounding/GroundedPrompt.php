<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Grounding;

use App\KnowledgeRetrieval\Domain\Completion\PromptMessage;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;

/**
 * Mensajes para el modelo y las fuentes que contienen, con el número con el
 * que puede citarlas.
 */
final readonly class GroundedPrompt
{
    /**
     * @param non-empty-list<PromptMessage>       $messages
     * @param non-empty-array<int, RetrievedChunk> $sources  por número de cita, desde 1
     * @param list<ConversationTurn>              $turns    turnos anteriores incluidos
     */
    public function __construct(
        public array $messages,
        public array $sources,
        public int $estimatedTokens,
        public array $turns = [],
    ) {
    }

    /**
     * Departamentos de todo lo que lee el modelo, también de los turnos
     * anteriores: la respuesta puede contener datos de cualquiera de ellos.
     *
     * @return list<SourceDepartmentId>
     */
    public function departmentIds(): array
    {
        $ids = [];
        foreach ($this->sources as $source) {
            $ids[$source->departmentId->value] = $source->departmentId;
        }
        foreach ($this->turns as $turn) {
            foreach ($turn->departmentIds as $id) {
                $ids[$id->value] = $id;
            }
        }

        return array_values($ids);
    }
}
