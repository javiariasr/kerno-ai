<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidQueryEmbedding;

/**
 * Vector de una pregunta y modelo que lo generó. Dos vectores solo se pueden
 * comparar si son del mismo modelo, aunque tengan las mismas dimensiones.
 */
final readonly class QueryEmbedding
{
    /** @var non-empty-list<float> */
    public array $values;

    /**
     * @param list<float|int> $values
     */
    public function __construct(
        array $values,
        int $expectedDimensions,
        public string $model,
    ) {
        if (\count($values) !== $expectedDimensions) {
            throw InvalidQueryEmbedding::wrongDimensions(\count($values), $expectedDimensions);
        }

        $floats = [];
        $isZero = true;
        foreach ($values as $position => $value) {
            $value = (float) $value;
            if (!is_finite($value)) {
                throw InvalidQueryEmbedding::notFinite($position);
            }
            $isZero = $isZero && 0.0 === $value;
            $floats[] = $value;
        }

        if ([] === $floats || $isZero) {
            throw InvalidQueryEmbedding::zeroVector();
        }

        $this->values = $floats;
    }
}
