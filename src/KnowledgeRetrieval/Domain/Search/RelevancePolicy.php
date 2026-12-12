<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidRelevancePolicy;

/**
 * Decide si lo encontrado basta para responder (D35). Si no basta, se
 * responde REFUSAL sin llegar a llamar al modelo.
 */
final readonly class RelevancePolicy
{
    /**
     * Texto literal de la especificación del Hito 3. No distingue entre "no
     * existe" y "no tienes acceso": decirlo revelaría que el dato existe en
     * otro departamento.
     */
    public const string REFUSAL = 'No dispongo de información autorizada en la documentación accesible para responder a esta consulta';

    /**
     * Medido con nomic-embed-text sobre documentos reales y un corpus
     * controlado (RelevanceCalibrationTest). Las dos poblaciones se solapan y
     * ningún valor las separa del todo. Subirlo a 0,69 evita casi todas las
     * preguntas ajenas, pero rechaza cuatro de cada diez con respuesta;
     * bajarlo a 0,64 deja pasar muchas más ajenas. Lo que se cuele aquí aún
     * tiene que superar las reglas del prompt y el validador de citas.
     */
    public const float DEFAULT_THRESHOLD = 0.67;

    public function __construct(
        public float $threshold = self::DEFAULT_THRESHOLD,
    ) {
        // Negado para rechazar también NAN, que no cumple ninguna comparación.
        if (!($threshold > 0.0 && $threshold <= 1.0)) {
            throw InvalidRelevancePolicy::threshold($threshold);
        }
    }

    public function accepts(RetrievedChunk $chunk): bool
    {
        return $chunk->exactCodeMatch
            || (null !== $chunk->similarity && $chunk->similarity >= $this->threshold);
    }

    /**
     * @param list<RetrievedChunk> $chunks
     */
    public function isAnswerable(array $chunks): bool
    {
        return array_any($chunks, $this->accepts(...));
    }
}
